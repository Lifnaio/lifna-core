<?php

declare(strict_types=1);

use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\CreateBackupJob;
use App\Jobs\RestoreBackupJob;
use App\Models\Backup;
use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupArchiveCryptor;
use App\Services\BackupService;
use App\Services\BackupTransferUrls;
use App\Services\DatabaseSanitizerService;
use App\Services\DataExportService;
use App\Services\EncryptedExportStream;
use App\Services\MockSiteProvisioningService;
use App\Services\PodBackupService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Seals like the Pod agent does (lifna-pod internal/sealed), so Core's reader is tested against it. */
function podSeal(string $plain, int $backupId): string
{
    $key = app(BackupArchiveCryptor::class)->podArchiveKey($backupId);
    [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
    $out = "LIFNA-BK2\0" . pack('P', $backupId) . $header;
    $chunks = str_split($plain, 1024 * 1024);
    foreach ($chunks as $i => $chunk) {
        $tag = $i === count($chunks) - 1 ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
        $out .= sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
    }

    return $out;
}

function codeTarball(): string
{
    $dir = sys_get_temp_dir() . '/lifna-pod-code-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);
    file_put_contents($dir . '/composer.json', '{}');
    exec('tar -czf ' . escapeshellarg($dir . '.tar.gz') . ' -C ' . escapeshellarg($dir) . ' .');

    return (string) file_get_contents($dir . '.tar.gz');
}

function filesTarball(): string
{
    $dir = sys_get_temp_dir() . '/lifna-pod-files-' . bin2hex(random_bytes(4));
    mkdir($dir . '/files', 0755, true);
    file_put_contents($dir . '/files/logo.png', 'png');
    exec('tar -czf ' . escapeshellarg($dir . '.tar.gz') . ' -C ' . escapeshellarg($dir) . ' files');

    return (string) file_get_contents($dir . '.tar.gz');
}

beforeEach(function (): void {
    Storage::fake('s3');
    config([
        'lifna.pod.enabled' => true,
        'lifna.backup.enabled' => true,
        'lifna.backup.encryption_key' => base64_encode(random_bytes(32)),
        'lifna.backup_offsite.disk' => 's3',
        'lifna.backup_offsite.prefix' => 'lifna-backups',
    ]);
    app()->instance(BackupTransferUrls::class, new class extends BackupTransferUrls
    {
        public function supports(string $disk): bool
        {
            return true;
        }

        public function upload(string $disk, string $path): array
        {
            return ['url' => "https://storage.test/{$path}?X-Amz-Signature=put", 'headers' => ['Content-Type' => 'application/octet-stream']];
        }

        public function download(string $disk, string $path): array
        {
            return ['url' => "https://storage.test/{$path}?X-Amz-Signature=get", 'headers' => []];
        }
    });

    // Plays the Pod: seals real archives with the key it was sent and "uploads" them to the fake disk.
    $this->pod = new class(app(PodJobService::class)) extends PodJobRunner
    {
        /** @var list<array{operation: string, params: array<string, mixed>, version: int}> */
        public array $calls = [];

        public ?string $failWith = null;

        public int $sizeSkew = 0;

        public bool $confirmScrub = true;

        /** @var array{exit_code: int, stdout: string, stderr: string} */
        public array $sql = ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];

        public ?Closure $onSql = null;

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = ['operation' => $operation, 'params' => $params, 'version' => $operationVersion];
            $job = new PodJob(['job_id' => 'test', 'operation' => $operation]);
            if ($this->failWith !== null) {
                return ['success' => false, 'result' => [], 'error' => $this->failWith, 'job' => $job];
            }
            $result = match ($operation) {
                'environment.backup' => $this->backup($params),
                'environment.drush' => ['exit_code' => 0, 'output' => ''],
                'environment.exec' => $this->onSql instanceof Closure ? ($this->onSql)($params) : $this->sql,
                default => [],
            };

            return ['success' => true, 'result' => $result, 'error' => null, 'job' => $job];
        }

        /** @param array<string, mixed> $params */
        private function backup(array $params): array
        {
            $payloads = ['db' => gzencode('SQLite format 3 rows'), 'files' => filesTarball(), 'code' => codeTarball()];
            $result = ['database_path' => '/var/www/html/db/drupal.sqlite'];
            foreach ($params['uploads'] as $kind => $upload) {
                $sealed = podSeal($payloads[$kind], $params['key_id']);
                expect(base64_decode((string) $params['key']))->toBe(app(BackupArchiveCryptor::class)->podArchiveKey($params['key_id']));
                Storage::disk('s3')->put(ltrim((string) parse_url((string) $upload['url'], PHP_URL_PATH), '/'), $sealed);
                $result[$kind] = ['bytes' => strlen($sealed) + $this->sizeSkew, 'sha256' => hash('sha256', $sealed)];
            }

            if (isset($params['scrub']) && $this->confirmScrub) {
                $result['scrub'] = ['applied' => array_column($params['scrub']['rules'], 'name'), 'skipped' => []];
            }

            return $result;
        }
    };
    app()->instance(PodJobRunner::class, $this->pod);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));
});

function podSiteEnvironment(array $capabilities = [PodBackupService::BACKUP_CAPABILITY, PodBackupService::RESTORE_CAPABILITY, 'environment.drush@1']): Environment
{
    $pod = Server::factory()->create(['slug' => 'pod-1', 'capabilities' => $capabilities]);
    $site = Site::factory()->create(['slug' => 'acme', 'db_driver' => 'sqlite', 'status' => 'active']);

    return Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'server_id' => $pod->id])->fresh();
}

test('a pod backup is sealed per backup, stored offsite only and verified', function (): void {
    $env = podSiteEnvironment();

    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    expect($backup->status)->toBe('complete')
        ->and($backup->db_path)->toBeNull()
        ->and($backup->storage_disk)->toBe('s3')
        ->and($backup->offsite_status)->toBe('complete')
        ->and($backup->verified_at)->not->toBeNull()
        ->and($backup->isPodArchive())->toBeTrue()
        ->and($backup->offsite_paths['db'])->toStartWith("lifna-backups/acme/main/{$backup->id}/db/")
        ->and($env->site->fresh()->last_backup_at)->not->toBeNull();
    Storage::disk('s3')->assertExists($backup->offsite_paths['files']);

    $sent = $this->pod->calls[0];
    expect($sent['operation'])->toBe('environment.backup')
        ->and($sent['params']['container'])->toBe('lifna-acme-main')
        ->and($sent['params']['key_id'])->toBe($backup->id)
        ->and($sent['params']['key'])->not->toBe(config('lifna.backup.encryption_key'));
});

test('checking a pod backup never copies its archives to the worker disk', function (): void {
    $env = podSiteEnvironment();
    $service = $this->partialMock(BackupService::class, function ($mock): void {
        $mock->shouldNotReceive('materializeForRestore');
    });

    expect($service->createAutomatedBackup($env->site, $env)->verified_at)->not->toBeNull();
});

test('each pod backup has its own key, so one archive cannot open another', function (): void {
    $cryptor = app(BackupArchiveCryptor::class);
    expect($cryptor->podArchiveKey(1))->not->toBe($cryptor->podArchiveKey(2));

    $sealed = podSeal(gzencode('rows'), 5);
    $relabelled = substr_replace($sealed, pack('P', 6), 10, 8);
    $path = tempnam(sys_get_temp_dir(), 'lifna-sealed-');
    file_put_contents($path, $relabelled);

    expect($cryptor->isEncryptedFile($path))->toBeTrue()
        ->and(fn () => $cryptor->decryptToTemporaryFile($path))->toThrow(RuntimeException::class);
    @unlink($path);
});

test('a pod backup fails clearly when backups are not configured or the agent is too old', function (array $config, ?array $capabilities, string $message): void {
    config($config);
    $env = $capabilities === null ? podSiteEnvironment() : podSiteEnvironment($capabilities);

    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    expect($backup->status)->toBe('failed')
        ->and($backup->notes)->toContain($message)
        ->and($this->pod->calls)->toBe([]);
})->with([
    'backups off' => [['lifna.backup.enabled' => false], null, 'LIFNA_BACKUPS_ENABLED'],
    'no key' => [['lifna.backup.encryption_key' => null], null, 'LIFNA_BACKUP_ENCRYPTION_KEY'],
    'no disk' => [['lifna.backup_offsite.disk' => null], null, 'LIFNA_BACKUP_OFFSITE_DISK'],
    'old agent' => [[], ['environment.drush@1'], 'older agent'],
]);

test('a pod backup fails when storage does not hold what the pod says it uploaded', function (): void {
    $this->pod->sizeSkew = 1;
    $env = podSiteEnvironment();

    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    expect($backup->status)->toBe('failed')->and($backup->notes)->toContain('not the size');
});

test('a failed pod backup records why, so the backups page can show it', function (): void {
    $this->pod->failWith = 'db archive: exit 1: drush: command not found';
    $env = podSiteEnvironment();

    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    expect($backup->status)->toBe('failed')
        ->and($backup->failure_reason)->toBe('The Pod could not take the backup: db archive: exit 1: drush: command not found');
});

test('a missing database reported by an agent with the faulty check points at the agent', function (string $version, bool $blamesAgent): void {
    $this->pod->failWith = 'this environment has no MariaDB database yet; finish the Drupal installer first';
    $env = podSiteEnvironment();
    $env->server->update(['pod_version' => $version]);

    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env->fresh());

    expect($backup->status)->toBe('failed')
        ->and(str_contains((string) $backup->failure_reason, 'needs updating to v0.3.5'))->toBe($blamesAgent)
        ->and(str_contains((string) $backup->failure_reason, 'finish the Drupal installer'))->toBe(! $blamesAgent)
        ->and(PodBackupService::isLastingFailure((string) $backup->failure_reason))->toBeTrue();
})->with([['0.3.4', true], ['v0.3.3', true], ['0.3.5', false], ['0.4.0', false], ['0.3.4-dev', false]]);

test('a long pod error still marks the backup failed', function (): void {
    $this->pod->failWith = 'db archive: exit 1: ' . str_repeat('x', 2000);
    $env = podSiteEnvironment();

    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    expect($backup->status)->toBe('failed')
        ->and(strlen((string) $backup->notes))->toBeLessThanOrEqual(255)
        ->and($backup->failure_reason)->toStartWith('The Pod could not take the backup: db archive: exit 1:');
});

test('restoring a pod backup sends the pod its checksums and key, then rebuilds caches', function (): void {
    $env = podSiteEnvironment();
    $user = User::factory()->create();
    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);
    $this->pod->calls = [];

    (new RestoreBackupJob($backup, $env, $user->id))->handle(app(SiteProvisioningService::class), app(App\Services\ActionRecorder::class), app(BackupService::class));

    $operations = array_column($this->pod->calls, 'operation');
    expect($operations)->toBe(['environment.backup', 'environment.restore', 'environment.drush']);
    $restore = $this->pod->calls[1]['params'];
    expect($restore['key_id'])->toBe($backup->id)
        ->and($restore['downloads']['db']['sha256'])->toBe($backup->archive_checksums['db'])
        ->and($restore['downloads']['files']['url'])->toContain($backup->offsite_paths['files'])
        ->and($env->fresh()->health_message)->toBe("Restored from backup #{$backup->id}");
});

/** @return array{Environment, Backup} */
function productionBackupAndTestEnvironment(): array
{
    $production = podSiteEnvironment([PodBackupService::BACKUP_CAPABILITY, PodBackupService::RESTORE_CAPABILITY, 'environment.drush@1', 'environment.exec@1']);
    $test = Environment::factory()->for($production->site)->create(['slug' => 'develop', 'type' => 'development', 'server_id' => $production->server_id]);

    return [$test->fresh(), app(BackupService::class)->createAutomatedBackup($production->site, $production)];
}

test('restoring a production backup to a test environment on a pod removes personal data', function (): void {
    [$test, $backup] = productionBackupAndTestEnvironment();
    $this->pod->calls = [];

    RestoreBackupJob::dispatchSync($backup, $test, User::factory()->create()->id);

    $restored = array_search('environment.restore', array_column($this->pod->calls, 'operation'), true);
    $after = array_column(array_column(array_slice($this->pod->calls, $restored), 'params'), 'stdin');
    expect($restored)->toBeInt()
        ->and(implode("\n", $after))->toContain('users_field_data')
        ->and($test->fresh()->health_message)->toBe("Restored from backup #{$backup->id}");
});

test('a production backup never reaches a test environment whose database cannot be scrubbed', function (): void {
    [$test, $backup] = productionBackupAndTestEnvironment();
    $this->pod->calls = [];
    $this->pod->sql = ['exit_code' => 1, 'stdout' => '', 'stderr' => 'no connection'];

    RestoreBackupJob::dispatchSync($backup, $test, User::factory()->create()->id);

    expect(array_column($this->pod->calls, 'operation'))->not->toContain('environment.restore');
});

test('a restore whose scrub fails says personal data is still there', function (): void {
    [$test, $backup] = productionBackupAndTestEnvironment();
    $this->pod->onSql = fn (array $params): array => ['exit_code' => $params['stdin'] === 'SELECT 1;' ? 0 : 1, 'stdout' => '', 'stderr' => 'gone'];

    RestoreBackupJob::dispatchSync($backup, $test, User::factory()->create()->id);

    expect($test->fresh()->health_message)->toContain('personal data could not be removed')
        ->and($backup->fresh()->restore_tested_at)->toBeNull();
});

test('a pod only restores backups taken on a pod', function (): void {
    $env = podSiteEnvironment();
    $local = Backup::create(['site_id' => $env->site_id, 'environment_id' => $env->id, 'status' => 'complete', 'storage_disk' => 'local', 'type' => 'manual']);

    expect(fn () => app(PodBackupService::class)->restore($local, $env))->toThrow(RuntimeException::class, 'taken on a Pod');
});

test('the nightly run backs up pod sites on a core without docker and skips the rest', function (): void {
    Queue::fake();
    config(['lifna.docker.enabled' => false]);
    $env = podSiteEnvironment();
    $local = Site::factory()->create(['status' => 'active']);
    Environment::factory()->for($local)->create(['type' => 'production']);

    $this->artisan('lifna:backup-sites')->assertSuccessful();

    Queue::assertPushed(CreateBackupJob::class, 1);
    Queue::assertPushed(CreateBackupJob::class, fn (CreateBackupJob $job): bool => (new ReflectionProperty($job, 'environment'))->getValue($job)->is($env));
});

test('the nightly run skips pod sites while backups are not configured', function (): void {
    Queue::fake();
    config(['lifna.backup_offsite.disk' => null]);
    podSiteEnvironment();

    $this->artisan('lifna:backup-sites')->expectsOutputToContain('LIFNA_BACKUP_OFFSITE_DISK')->assertSuccessful();

    Queue::assertNothingPushed();
});

test('discarding a pod backup deletes its offsite archives', function (): void {
    $env = podSiteEnvironment();
    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    app(BackupService::class)->discardBackup($backup);

    Storage::disk('s3')->assertMissing($backup->offsite_paths['db']);
    Storage::disk('s3')->assertMissing($backup->offsite_paths['files']);
});

test('a pod backup that fails after uploading can still be discarded', function (): void {
    $env = podSiteEnvironment();
    $this->pod->sizeSkew = 1;
    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);
    expect($backup->status)->toBe('failed')->and(Storage::disk('s3')->allFiles())->toHaveCount(2);

    app(BackupService::class)->discardBackup($backup);

    expect(Storage::disk('s3')->allFiles())->toBe([]);
});

test('the owner can download a decrypted copy of a pod backup', function (): void {
    $env = podSiteEnvironment();
    $backup = app(BackupService::class)->createAutomatedBackup($env->site, $env);

    $response = $this->actingAs($env->site->user)->get(route('backups.download', [$env->site->slug, $backup->id, 'db']));

    $response->assertOk();
    expect(gzdecode((string) file_get_contents($response->baseResponse->getFile()->getPathname())))->toBe('SQLite format 3 rows');
});

test('back up now explains why a pod environment cannot be backed up', function (): void {
    Queue::fake();
    config(['lifna.backup.enabled' => false]);
    $env = podSiteEnvironment();

    $this->actingAs($env->site->user)
        ->post(route('backups.store', [$env->site->slug, $env->slug]))
        ->assertSessionHas('error', 'Backups on Pods need LIFNA_BACKUPS_ENABLED=true.');

    $this->actingAs($env->site->user)
        ->get(route('sites.backups', [$env->site->slug, 'env' => $env->slug]))
        ->assertSee('Backups are not running for this environment');
    Queue::assertNotPushed(CreateBackupJob::class);
});

test('presigned transfer urls name the bucket object and carry no credentials beyond the signature', function (): void {
    config(['filesystems.disks.pod-backups' => ['driver' => 's3', 'key' => 'AKIDEXAMPLE', 'secret' => 'not-in-the-url', 'region' => 'fsn1', 'bucket' => 'lifna-backups', 'endpoint' => 'https://fsn1.your-objectstorage.com', 'use_path_style_endpoint' => true, 'throw' => true]]);
    $urls = new BackupTransferUrls;

    $upload = $urls->upload('pod-backups', 'lifna-backups/acme/main/7/db/db.sql.gz.enc');
    $download = $urls->download('pod-backups', 'lifna-backups/acme/main/7/db/db.sql.gz.enc');

    expect($urls->supports('pod-backups'))->toBeTrue()
        ->and($urls->supports('local'))->toBeFalse()
        ->and($upload['url'])->toStartWith('https://fsn1.your-objectstorage.com/lifna-backups/lifna-backups/acme/main/7/db/db.sql.gz.enc?')
        ->and($upload['url'])->toContain('X-Amz-Signature=')
        ->and($upload['url'])->not->toContain('not-in-the-url')
        ->and($download['url'])->not->toBe($upload['url']);
});

test('a database export from a pod is cut from a fresh backup that is discarded afterwards', function (): void {
    Queue::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $env = podSiteEnvironment();
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);

    try {
        $export = app(DataExportService::class)->createExport($user, $env->site, $env, 'site_db', queue: false);

        expect($export->status)->toBe('ready')
            ->and($export->failure_reason)->toBeNull();
        $input = fopen($export->file_path, 'rb');
        $output = fopen('php://memory', 'w+b');
        app(EncryptedExportStream::class)->decrypt($input, $output, $export->getExportKeyDecrypted());
        rewind($output);
        expect(gzdecode((string) stream_get_contents($output)))->toBe('SQLite format 3 rows');
        fclose($input);
        fclose($output);

        $snapshot = Backup::withTrashed()->where('type', 'export')->sole();
        expect($snapshot->trashed())->toBeTrue()
            ->and($this->pod->calls[0]['operation'])->toBe('environment.backup');
        Storage::disk('s3')->assertMissing($snapshot->offsite_paths['db']);
        Storage::disk('s3')->assertMissing($snapshot->offsite_paths['files']);
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('without local docker a finished export moves to shared storage and downloads from there', function (): void {
    Queue::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set(['lifna.exports_path' => $exportsPath, 'lifna.docker.enabled' => false]);
    $env = podSiteEnvironment();
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);

    try {
        $export = app(DataExportService::class)->createExport($user, $env->site, $env, 'site_db', queue: false);

        expect($export->status)->toBe('ready')
            ->and($export->storage_disk)->toBe('s3')
            ->and($export->file_path)->toStartWith("lifna-exports/{$env->site_id}/export-{$export->id}-")
            ->and($export->file_size)->toBeGreaterThan(0)
            ->and(File::allFiles($exportsPath))->toBe([]);
        Storage::disk('s3')->assertExists($export->file_path);

        $response = $this->actingAs($user)->get($export->downloadUrl())->assertOk();
        expect(gzdecode($response->streamedContent()))->toBe('SQLite format 3 rows');

        DataExportRequest::whereKey($export->id)->update(['expires_at' => now()->subMinute()]);
        app(DataExportService::class)->expireOldExports();
        Storage::disk('s3')->assertMissing($export->file_path);
        expect($export->fresh()->status)->toBe('expired');
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('deleting an export removes it from shared storage', function (): void {
    $env = podSiteEnvironment();
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);
    Storage::disk('s3')->put('lifna-exports/1/export-1-a.encrypted', 'sealed');
    $export = DataExportRequest::create([
        'user_id' => $user->id, 'site_id' => $env->site_id, 'environment_id' => $env->id, 'type' => 'site_db', 'status' => 'ready',
        'storage_disk' => 's3', 'file_path' => 'lifna-exports/1/export-1-a.encrypted', 'expires_at' => now()->addHour(),
    ]);

    $this->actingAs($user)->delete(route('exports.destroy', $export))->assertRedirect();

    Storage::disk('s3')->assertMissing('lifna-exports/1/export-1-a.encrypted');
});

test('a pod export that cannot take its backup fails with the reason', function (): void {
    Queue::fake();
    Notification::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $env = podSiteEnvironment();
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);
    $this->pod->failWith = 'container lifna-acme-main is not running';

    try {
        $export = app(DataExportService::class)->createExport($user, $env->site, $env, 'site_files', queue: false);

        expect($export->status)->toBe('failed')
            ->and($export->failure_reason)->toContain('container lifna-acme-main is not running');
        Notification::assertNothingSent();
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('a pod export says plainly when the agent cannot take backups', function (): void {
    Queue::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $env = podSiteEnvironment(['environment.drush@1']);
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);

    try {
        $export = app(DataExportService::class)->createExport($user, $env->site, $env, 'site_db', queue: false);

        expect($export->status)->toBe('failed')
            ->and($export->failure_reason)->toContain('older agent without backups')
            ->and($this->pod->calls)->toBe([]);
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('code exports wait for the Pod to be updated', function (): void {
    $env = podSiteEnvironment();
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('exports.create', [$env->site->slug, 'tab' => 'export']))
        ->assertOk()
        ->assertSee('Waiting for a server update');
    $this->actingAs($user)
        ->post(route('exports.store', $env->site->slug), ['environment_id' => $env->id, 'type' => 'full_site', 'gdpr_acknowledged' => '1'])
        ->assertSessionHasErrors('type');

    expect(DataExportRequest::count())->toBe(0)
        ->and(fn () => app(SiteProvisioningService::class)->streamExportComponent($env, 'code', fn (): null => null))
        ->toThrow(ServerExecutionUnavailableException::class, 'needs an update before Lifna can export its code');
});

test('a complete site export is cut from one copy of the site, which is then deleted', function (): void {
    Queue::fake();
    Notification::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $env = podSiteEnvironment([PodBackupService::BACKUP_CAPABILITY, PodBackupService::COPY_CAPABILITY]);
    $user = User::factory()->create();
    $env->site->update(['user_id' => $user->id]);

    try {
        $this->actingAs($user)->get(route('exports.create', [$env->site->slug, 'tab' => 'export']))->assertOk()->assertDontSee('Waiting for a server update');
        $export = app(DataExportService::class)->createExport($user, $env->site, $env, 'full_site', queue: false);

        expect($export->failure_reason)->toBeNull()
            ->and($export->status)->toBe('ready')
            ->and($this->pod->calls)->toHaveCount(1)
            ->and($this->pod->calls[0]['version'])->toBe(2)
            ->and(array_keys($this->pod->calls[0]['params']['uploads']))->toBe(['db', 'files', 'code'])
            ->and(Storage::disk('s3')->allFiles('lifna-backups'))->toBe([])
            ->and(Backup::count())->toBe(0)
            ->and($env->site->fresh()->last_backup_at)->toBeNull();

        $archive = $exportsPath . '/check.tar.gz';
        file_put_contents($archive, $this->actingAs($user)->get($export->downloadUrl())->assertOk()->streamedContent());
        exec('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($exportsPath), result_code: $exit);
        expect($exit)->toBe(0)
            ->and(gzdecode((string) file_get_contents($exportsPath . '/database.sqlite.gz')))->toBe('SQLite format 3 rows')
            ->and((string) shell_exec('tar -tzf ' . escapeshellarg($exportsPath . '/files.tar.gz')))->toContain('files/logo.png')
            ->and((string) shell_exec('tar -tzf ' . escapeshellarg($exportsPath . '/code.tar.gz')))->toContain('composer.json');
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('a code export copies nothing but the code', function (): void {
    $env = podSiteEnvironment([PodBackupService::BACKUP_CAPABILITY, PodBackupService::COPY_CAPABILITY]);
    $received = '';

    $result = app(SiteProvisioningService::class)->streamExportComponent($env, 'code', function (string $chunk) use (&$received): void {
        $received .= $chunk;
    });

    expect($result['success'])->toBeTrue()
        ->and(array_keys($this->pod->calls[0]['params']['uploads']))->toBe(['code'])
        ->and(bin2hex(substr($received, 0, 2)))->toBe('1f8b');
});

test('a dev kit of production has personal data removed and other exports keep it', function (string $type, string $envType, bool $scrubbed): void {
    Notification::fake();
    $exportsPath = storage_path('framework/testing/pod-export-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $env = podSiteEnvironment([PodBackupService::BACKUP_CAPABILITY, PodBackupService::COPY_CAPABILITY]);
    $env->update(['type' => $envType]);

    try {
        $export = app(DataExportService::class)->createExport($env->site->user, $env->site, $env, $type, queue: false);

        expect($export->status)->toBe('ready')
            ->and($this->pod->calls[0]['version'])->toBe(2)
            ->and($this->pod->calls[0]['params']['scrub']['rules'] ?? null)
            ->toBe($scrubbed ? app(DatabaseSanitizerService::class)->resolveRules($env) : null);
    } finally {
        File::deleteDirectory($exportsPath);
    }
})->with([
    'dev kit of production' => ['local_dev_kit', 'production', true],
    'dev kit of a test environment' => ['local_dev_kit', 'staging', false],
    'complete site of production' => ['full_site', 'production', false],
]);

test('a dev kit fails when the Pod does not confirm that personal data was removed', function (): void {
    $exportsPath = storage_path('framework/testing/pod-export-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $this->pod->confirmScrub = false;
    $env = podSiteEnvironment([PodBackupService::BACKUP_CAPABILITY, PodBackupService::COPY_CAPABILITY]);

    try {
        $export = app(DataExportService::class)->createExport($env->site->user, $env->site, $env, 'local_dev_kit', queue: false);

        expect($export->status)->toBe('failed')
            ->and($export->failure_reason)->toContain('did not confirm that personal data was removed')
            ->and($export->file_size)->toBeNull();
    } finally {
        File::deleteDirectory($exportsPath);
    }
});
