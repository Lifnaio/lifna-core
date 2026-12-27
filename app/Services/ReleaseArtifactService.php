<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ReleaseArtifactException;
use App\Models\Environment;
use App\Models\Release;
use App\Models\Site;
use FilesystemIterator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * Packages a built codebase into an immutable, signed release archive, publishes it,
 * and hands verified copies to deploys. Never needs access to the Git repository.
 */
class ReleaseArtifactService
{
    /** Directory names never shipped, wherever they appear. */
    private const array EXCLUDED_DIRECTORIES = [
        '.git', '.svn', '.hg', '.ssh', '.aws', '.gnupg', '.ddev', '.idea', '.vscode',
        'node_modules', '.cache', '.composer', '.npm', '.yarn',
    ];

    /** Top-level directories that hold per-environment data, not code. */
    private const array EXCLUDED_ROOT_DIRECTORIES = ['db', 'private', 'private_files', 'backups'];

    /** Basename patterns (fnmatch) never shipped. */
    private const array EXCLUDED_FILES = [
        '.env', '.env.*', 'auth.json', '.npmrc', '.yarnrc.yml', '.netrc', '.htpasswd', '.git-credentials',
        'id_rsa', 'id_rsa.*', 'id_ed25519', 'id_ed25519.*', 'id_ecdsa', 'id_ecdsa.*', 'id_dsa', 'id_dsa.*',
        'settings.local.php', 'lifna.settings.php', 'lifna-healthz', '.lifna-*',
        '*.sql', '*.sql.gz', '*.sqlite', '*.sqlite3', '*.mysql', '*.dump',
    ];

    /** Key material outside third-party code. Inside vendor/ it is often a legitimate CA bundle. */
    private const array EXCLUDED_KEY_FILES = ['*.pem', '*.key', '*.p12', '*.pfx', '*.jks'];

    /** Templates people commit on purpose; they hold placeholders, not values. */
    private const array ALLOWED_FILES = ['.env.example', '.env.dist', '.env.sample'];

    /** @var array<string, string> label => pattern */
    private const array SECRET_PATTERNS = [
        'private key' => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----/',
        'GitHub token' => '/\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_\w{50,})\b/',
        'GitLab token' => '/\bglpat-[A-Za-z0-9_\-]{20,}\b/',
        'AWS access key' => '/\bAKIA[0-9A-Z]{16}\b/',
        'Stripe secret key' => '/\b(?:sk|rk)_live_[A-Za-z0-9]{20,}\b/',
        'Slack token' => '/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/',
    ];

    /** Drupal settings files must get database passwords at runtime from lifna.settings.php. */
    private const string SETTINGS_PASSWORD_PATTERN = '/[\'"]password[\'"]\s*=>\s*[\'"][^\'"]+[\'"]/';

    public function __construct(private readonly ReleaseSigner $signer) {}

    /**
     * @param  array{commit: string, ref?: string|null, repository?: string|null, builder?: string|null, validation?: array<string, mixed>, build_commands?: string|null}  $source
     * @param  list<string>  $knownSecrets  Values that must not appear anywhere in the artifact, e.g. the build's Git credential.
     * @param  Release|null  $release  A row the builder opened earlier; a new one is created when null.
     */
    public function package(Site $site, string $sourceDir, array $source, array $knownSecrets = [], ?Release $release = null): Release
    {
        $commit = strtolower(trim($source['commit']));
        if (preg_match('/^[0-9a-f]{40}$|^[0-9a-f]{64}$/', $commit) !== 1) {
            throw new ReleaseArtifactException('A release needs the full source commit SHA.');
        }

        $root = realpath($sourceDir);
        if ($root === false || ! is_dir($root)) {
            throw new ReleaseArtifactException('The build workspace does not exist.');
        }

        $attributes = [
            'source_repository' => $this->withoutCredentials($source['repository'] ?? null),
            'source_commit' => $commit,
            'source_ref' => $source['ref'] ?? null,
            'status' => 'building',
            'validation' => $source['validation'] ?? null,
        ];
        if ($release instanceof Release) {
            if ($release->site_id !== $site->id) {
                throw new ReleaseArtifactException('The release record belongs to another site.');
            }
            $release->update($attributes);
        } else {
            $release = $site->releases()->create($attributes);
        }

        $tempDir = storage_path('app/release-builds/' . $release->uid);
        $published = [];
        $disk = $this->disk();

        try {
            if (! is_dir($tempDir) && ! mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
                throw new ReleaseArtifactException('Could not create the packaging directory.');
            }

            ['files' => $files, 'excluded' => $excluded] = $this->collectFiles($root, array_values(array_filter($knownSecrets, fn (string $s): bool => strlen($s) >= 8)));
            if ($files === []) {
                throw new ReleaseArtifactException('The build workspace has no files to package.');
            }

            $archive = $tempDir . '/release.tar.gz';
            $this->createArchive($root, $files, $tempDir . '/files.list', $archive);

            $size = (int) filesize($archive);
            if ($size > config()->integer('lifna.releases.max_artifact_bytes')) {
                throw new ReleaseArtifactException('The release archive is larger than LIFNA_RELEASES_MAX_ARTIFACT_BYTES.');
            }
            $digest = 'sha256:' . hash_file('sha256', $archive);

            $composer = $this->composerMetadata($root);
            $builtAt = now();
            $basePath = trim(config()->string('lifna.releases.prefix', 'releases'), '/') . '/' . $site->id . '/' . $release->uid;
            $artifactPath = $basePath . '.tar.gz';

            $manifest = [
                'schema' => 1,
                'release' => $release->uid,
                'site_id' => $site->id,
                'source' => [
                    'repository' => $release->source_repository,
                    'commit' => $commit,
                    'ref' => $release->source_ref,
                ],
                'built_at' => $builtAt->toIso8601String(),
                'builder' => $source['builder'] ?? 'lifna-core',
                // Signed, so reuse can tell releases built with different environment build commands apart.
                'build_commands' => $source['build_commands'] ?? null,
                'runtime' => $composer['runtime'],
                'artifact' => [
                    'path' => basename($artifactPath),
                    'size' => $size,
                    'digest' => $digest,
                    'files' => count($files),
                ],
                'dependencies' => $composer['packages'],
                'validation' => $source['validation'] ?? [],
                'excluded' => $excluded,
                'signing_key_id' => $this->signer->currentKeyId(),
            ];
            $manifestJson = $this->canonicalJson($manifest);
            $signature = $this->signer->sign($manifestJson);

            // Immutability: an existing object under this id means something is wrong; never replace it.
            foreach ([$artifactPath, $basePath . '.json', $basePath . '.sig'] as $path) {
                if ($disk->exists($path)) {
                    throw new ReleaseArtifactException("Refusing to overwrite existing release object {$path}.");
                }
            }

            $stream = fopen($archive, 'rb');
            if ($stream === false) {
                throw new ReleaseArtifactException('Could not read the release archive.');
            }
            try {
                $published[] = $artifactPath;
                $disk->writeStream($artifactPath, $stream);
            } finally {
                fclose($stream);
            }
            if ($disk->size($artifactPath) !== $size) {
                throw new ReleaseArtifactException('The published archive size does not match the built archive.');
            }
            $published[] = $basePath . '.json';
            $disk->put($basePath . '.json', $manifestJson);
            $published[] = $basePath . '.sig';
            $disk->put($basePath . '.sig', $signature);

            $release->update([
                'status' => 'published',
                'storage_disk' => $this->diskName(),
                'artifact_path' => $artifactPath,
                'artifact_size' => $size,
                'artifact_digest' => $digest,
                'signing_key_id' => $manifest['signing_key_id'],
                'runtime' => $composer['runtime'],
                'dependencies' => $composer['packages'],
                'provenance' => ['builder' => $manifest['builder'], 'build_commands' => $manifest['build_commands'], 'excluded' => $excluded, 'files' => count($files)],
                'built_at' => $builtAt,
                'published_at' => now(),
            ]);

            return $release->refresh();
        } catch (\Throwable $e) {
            foreach ($published as $path) {
                try {
                    $disk->delete($path);
                } catch (\Throwable) {
                    // Best effort: an orphaned object is unreferenced and harmless.
                }
            }
            $release->update(['status' => 'failed', 'failure_reason' => $this->redact($e->getMessage(), $knownSecrets)]);

            throw $e instanceof ReleaseArtifactException ? $e : new ReleaseArtifactException($this->redact($e->getMessage(), $knownSecrets), 0, $e);
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * Download a release for an environment and prove it is the signed, untampered artifact
     * built for that environment's site. Returns the local archive path; the caller deletes it.
     */
    public function fetchVerified(Release $release, Environment $environment, string $destinationDir): string
    {
        if (! $release->isPublished() || $release->artifact_path === null || $release->artifact_digest === null) {
            throw new ReleaseArtifactException("Release {$release->uid} is not available for deployment.");
        }
        if ($release->site_id !== $environment->site_id) {
            Log::warning('Refused cross-site release deployment', ['release' => $release->uid, 'environment_id' => $environment->id]);

            throw new ReleaseArtifactException("Release {$release->uid} does not belong to this site.");
        }

        $disk = $this->diskFor($release);
        $manifestJson = $disk->get((string) $release->manifestPath());
        $signature = $disk->get((string) $release->signaturePath());
        if (! is_string($manifestJson) || ! is_string($signature)) {
            throw new ReleaseArtifactException("Release {$release->uid} is missing its manifest or signature.");
        }

        try {
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestJson, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ReleaseArtifactException("Release {$release->uid} has an unreadable manifest.");
        }

        $keyId = is_string($manifest['signing_key_id'] ?? null) ? $manifest['signing_key_id'] : '';
        if (! $this->signer->verify($manifestJson, $signature, $keyId)) {
            throw new ReleaseArtifactException("Release {$release->uid} failed signature verification.");
        }

        $expected = [
            'release' => $release->uid,
            'site_id' => $environment->site_id,
            'source.commit' => $release->source_commit,
            'artifact.digest' => $release->artifact_digest,
            'artifact.size' => $release->artifact_size,
        ];
        foreach ($expected as $key => $value) {
            if (data_get($manifest, $key) !== $value) {
                throw new ReleaseArtifactException("Release {$release->uid} manifest does not match the release record ({$key}).");
            }
        }

        if (! is_dir($destinationDir) && ! mkdir($destinationDir, 0700, true) && ! is_dir($destinationDir)) {
            throw new ReleaseArtifactException('Could not create the download directory.');
        }
        $target = rtrim($destinationDir, '/') . '/' . $release->uid . '.tar.gz';

        $in = $disk->readStream($release->artifact_path);
        $out = fopen($target, 'wb');
        if (! is_resource($in) || $out === false) {
            throw new ReleaseArtifactException("Release {$release->uid} archive could not be downloaded.");
        }
        $hash = hash_init('sha256');
        $size = 0;
        while (! feof($in)) {
            $chunk = fread($in, 1024 * 1024);
            if ($chunk === false) {
                break;
            }
            hash_update($hash, $chunk);
            $size += strlen($chunk);
            fwrite($out, $chunk);
        }
        fclose($in);
        fclose($out);

        if ($size !== $release->artifact_size || ! hash_equals($release->artifact_digest, 'sha256:' . hash_final($hash))) {
            @unlink($target);

            throw new ReleaseArtifactException("Release {$release->uid} archive does not match its recorded digest.");
        }

        return $target;
    }

    public function deleteArtifact(Release $release): void
    {
        if ($release->artifact_path === null) {
            return;
        }

        if (! $this->diskFor($release)->delete(array_filter([$release->artifact_path, $release->manifestPath(), $release->signaturePath()]))) {
            throw new \RuntimeException("Release {$release->uid} could not be deleted from storage.");
        }
    }

    /**
     * @param  list<string>  $knownSecrets
     * @return array{files: list<string>, excluded: list<string>}
     */
    private function collectFiles(string $root, array $knownSecrets): array
    {
        $files = [];
        $excluded = [];
        $skipScan = array_values(array_filter(config()->array('lifna.releases.content_scan_skip', []), is_string(...)));
        $maxScanBytes = config()->integer('lifna.releases.content_scan_max_bytes', 2 * 1024 * 1024);

        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO);
        $filter = new RecursiveCallbackFilterIterator($directory, function (SplFileInfo $file) use ($root, &$excluded, $skipScan): bool {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($this->isExcluded($relative, $file->isDir() && ! $file->isLink(), $skipScan)) {
                $excluded[] = $relative . ($file->isDir() && ! $file->isLink() ? '/' : '');

                return false;
            }

            return true;
        });

        foreach (new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST) as $file) {
            /** @var SplFileInfo $file */
            $relative = substr($file->getPathname(), strlen($root) + 1);

            if ($file->isLink()) {
                $this->assertSafeLink($root, $file, $relative);
                $files[] = $relative;

                continue;
            }
            if ($file->isDir()) {
                continue;
            }
            if (! $file->isFile()) {
                throw new ReleaseArtifactException("Unsupported file type in build output: {$relative}");
            }

            $this->scanForSecrets($file, $relative, $knownSecrets, $this->isThirdParty($relative, $skipScan), $maxScanBytes);
            $files[] = $relative;
        }

        sort($files);
        sort($excluded);

        return ['files' => $files, 'excluded' => $excluded];
    }

    /** @param  list<string>  $skipScan */
    private function isExcluded(string $relative, bool $isDir, array $skipScan): bool
    {
        $name = basename($relative);
        $isRoot = ! str_contains($relative, '/');

        if ($isDir) {
            return in_array($name, self::EXCLUDED_DIRECTORIES, true)
                || ($isRoot && in_array($name, self::EXCLUDED_ROOT_DIRECTORIES, true))
                // Drupal public and private file directories: web/sites/default/files, sites/*/private, …
                || preg_match('#(^|/)sites/[^/]+/(files|private)$#', $relative) === 1;
        }

        if (in_array($name, self::ALLOWED_FILES, true)) {
            return false;
        }
        foreach (self::EXCLUDED_FILES as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }
        if (! $this->isThirdParty($relative, $skipScan)) {
            foreach (self::EXCLUDED_KEY_FILES as $pattern) {
                if (fnmatch($pattern, $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param  list<string>  $skipScan */
    private function isThirdParty(string $relative, array $skipScan): bool
    {
        foreach ($skipScan as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function assertSafeLink(string $root, SplFileInfo $file, string $relative): void
    {
        $target = (string) readlink($file->getPathname());
        $resolved = $this->normalisePath(str_starts_with($target, '/') ? $target : dirname($file->getPathname()) . '/' . $target);

        // A link out of the tree could expose host files to the site once extracted on a server.
        if (str_starts_with($target, '/') || ($resolved !== $root && ! str_starts_with($resolved, $root . '/'))) {
            throw new ReleaseArtifactException("Symlink {$relative} points outside the release.");
        }
    }

    /** @param  list<string>  $knownSecrets */
    private function scanForSecrets(SplFileInfo $file, string $relative, array $knownSecrets, bool $thirdParty, int $maxBytes): void
    {
        if ($file->getSize() > $maxBytes || ($thirdParty && $knownSecrets === [])) {
            return;
        }

        $contents = (string) file_get_contents($file->getPathname());

        foreach ($knownSecrets as $secret) {
            if (str_contains($contents, $secret)) {
                throw new ReleaseArtifactException("Build credential found in {$relative}. The release was not published.");
            }
        }

        if ($thirdParty) {
            return;
        }

        foreach (self::SECRET_PATTERNS as $label => $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                throw new ReleaseArtifactException("Possible {$label} found in {$relative}. Remove it from the repository, rotate it, and build again.");
            }
        }

        if (fnmatch('settings*.php', basename($relative)) && preg_match(self::SETTINGS_PASSWORD_PATTERN, $contents) === 1) {
            throw new ReleaseArtifactException("Hard-coded database password found in {$relative}. Lifna injects database credentials at runtime.");
        }
    }

    /** @param  list<string>  $files */
    private function createArchive(string $root, array $files, string $listPath, string $archive): void
    {
        file_put_contents($listPath, implode("\0", $files) . "\0");

        $process = new Process([
            'tar', '--create', '--gzip', '--file=' . $archive,
            '--directory=' . $root, '--no-recursion', '--null', '--files-from=' . $listPath,
            '--owner=0', '--group=0', '--numeric-owner',
        ]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new ReleaseArtifactException('Packaging failed: ' . trim($process->getErrorOutput()));
        }
    }

    /** @return array{runtime: array<string, mixed>, packages: array<string, string>} */
    private function composerMetadata(string $root): array
    {
        $runtime = ['php' => null, 'extensions' => []];
        $packages = [];

        $composerJson = $this->readJson($root . '/composer.json');
        foreach ((array) ($composerJson['require'] ?? []) as $name => $constraint) {
            if ($name === 'php') {
                $runtime['php'] = $constraint;
            } elseif (str_starts_with((string) $name, 'ext-')) {
                $runtime['extensions'][] = substr((string) $name, 4);
            }
        }

        $lock = $this->readJson($root . '/composer.lock');
        if (is_string(data_get($lock, 'platform.php'))) {
            $runtime['php'] = data_get($lock, 'platform.php');
        }
        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $package) {
                if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                    $packages[$package['name']] = $package['version'];
                }
            }
        }
        ksort($packages);
        sort($runtime['extensions']);

        return ['runtime' => $runtime, 'packages' => $packages];
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array<string, mixed>  $data */
    private function canonicalJson(array $data): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return json_encode($sort($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function withoutCredentials(?string $url): ?string
    {
        return $url === null ? null : preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]+@#i', '$1', $url);
    }

    /** @param  list<string>  $secrets */
    private function redact(string $message, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $message = str_replace($secret, '[REDACTED]', $message);
            }
        }

        return app(LogRedactor::class)->redact($message);
    }

    private function normalisePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '') {
                continue;
            }
            if ($part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return '/' . implode('/', $parts);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            /** @var SplFileInfo $item */
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function diskName(): string
    {
        return config()->string('lifna.releases.disk', 'releases');
    }

    private function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    private function diskFor(Release $release): Filesystem
    {
        return Storage::disk($release->storage_disk ?: $this->diskName());
    }
}
