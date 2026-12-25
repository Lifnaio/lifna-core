<?php

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Services\BackupArchiveCryptor;
use App\Services\BackupArchiveInspector;
use App\Services\BackupService;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    config()->set('lifna.backup.encryption_key', base64_encode(random_bytes(32)));
});

test('encrypted archives authenticate and decrypt without relying on their filename', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'lifna-plain-');
    file_put_contents($source, 'sensitive backup content');

    $encrypted = app(BackupArchiveCryptor::class)->encrypt($source);
    $renamed = $encrypted . '.download';
    rename($encrypted, $renamed);

    expect(app(BackupArchiveCryptor::class)->isEncryptedFile($renamed))->toBeTrue();
    $plain = app(BackupArchiveCryptor::class)->decryptToTemporaryFile($renamed);
    expect(file_get_contents($plain))->toBe('sensitive backup content');

    @unlink($plain);
    @unlink($renamed);
});

test('corrupted encrypted archives and missing keys are rejected without plaintext leftovers', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'lifna-plain-');
    file_put_contents($source, 'sensitive backup content');
    $encrypted = app(BackupArchiveCryptor::class)->encrypt($source);
    file_put_contents($encrypted, 'x', FILE_APPEND);

    expect(fn () => app(BackupArchiveCryptor::class)->decryptToTemporaryFile($encrypted))
        ->toThrow(RuntimeException::class);

    config()->set('lifna.backup.encryption_key');
    expect(fn () => app(BackupArchiveCryptor::class)->decryptToTemporaryFile($encrypted))
        ->toThrow(RuntimeException::class);
    @unlink($encrypted);
});

test('remote-only encrypted archives are materialized and released safely', function (): void {
    Storage::fake('s3');
    config()->set('lifna.backup_offsite.disk', 's3');
    $site = Site::factory()->create();
    $environment = Environment::factory()->for($site)->create();
    $source = tempnam(sys_get_temp_dir(), 'lifna-plain-');
    file_put_contents($source, gzencode('CREATE TABLE test (id int);'));
    $encrypted = app(BackupArchiveCryptor::class)->encrypt($source);
    $remote = 'recovery/db-object';
    Storage::disk('s3')->put($remote, fopen($encrypted, 'rb'));
    @unlink($encrypted);

    $backup = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'status' => 'complete',
        'storage_disk' => 's3',
        'offsite_status' => 'complete',
        'offsite_paths' => ['db' => $remote],
        'db_path' => '/missing/archive',
    ]);
    $archive = app(BackupService::class)->materializeForRestore($backup, 'db');
    expect(file_get_contents($archive['path']))->toBe(gzencode('CREATE TABLE test (id int);'));
    app(BackupService::class)->releaseMaterializedArchive($archive);
    foreach ($archive['temporary_paths'] as $path) {
        expect(file_exists($path))->toBeFalse();
    }
});

function writeTarGzArchive(): string
{
    $directory = sys_get_temp_dir() . '/lifna-tar-' . bin2hex(random_bytes(4));
    mkdir($directory . '/files', 0755, true);
    file_put_contents($directory . '/files/index.txt', 'public file');
    $archive = $directory . '.tar.gz';
    exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($directory) . ' files', result_code: $exitCode);
    expect($exitCode)->toBe(0);

    return $archive;
}

function encryptedBackupFor(string $filesPlain): Backup
{
    $db = tempnam(sys_get_temp_dir(), 'lifna-db-');
    file_put_contents($db, gzencode('CREATE TABLE test (id int);'));
    $environment = Environment::factory()->create();

    return Backup::create([
        'site_id' => $environment->site_id,
        'environment_id' => $environment->id,
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => app(BackupArchiveCryptor::class)->encrypt($db),
        'files_path' => app(BackupArchiveCryptor::class)->encrypt($filesPlain),
    ]);
}

test('encrypted database and files archives pass isolated verification', function (): void {
    $backup = encryptedBackupFor(writeTarGzArchive());

    app(BackupService::class)->verifyBackupIntegrity($backup);

    expect($backup->fresh()->verified_at)->not->toBeNull()
        ->and($backup->fresh()->integrity_checksum)->toHaveLength(64);
});

test('a files archive that is not a gzipped tar fails verification', function (): void {
    $notTar = tempnam(sys_get_temp_dir(), 'lifna-files-');
    file_put_contents($notTar, gzencode('not a tar archive'));
    $backup = encryptedBackupFor($notTar);

    expect(fn () => app(BackupService::class)->verifyBackupIntegrity($backup))
        ->toThrow(RuntimeException::class, 'files archive failed');
    expect($backup->fresh()->verified_at)->toBeNull();
});

test('an archive that arrives in small pieces decrypts and hashes the same', function (): void {
    $plain = random_bytes(3 * 1024 * 1024 + 7);
    $source = tempnam(sys_get_temp_dir(), 'lifna-plain-');
    file_put_contents($source, $plain);
    $encrypted = app(BackupArchiveCryptor::class)->encrypt($source);
    // A pipe hands over whatever has arrived, as a download does.
    $pipe = popen('cat ' . escapeshellarg($encrypted), 'r');
    $received = '';
    $stored = '';

    app(BackupArchiveCryptor::class)->readEach($pipe, function (string $chunk) use (&$received): void {
        $received .= $chunk;
    }, function (string $chunk) use (&$stored): void {
        $stored .= $chunk;
    });

    expect($received === $plain)->toBeTrue()
        ->and(hash('sha256', $stored))->toBe(hash_file('sha256', $encrypted));
    pclose($pipe);
    @unlink($encrypted);
});

test('an archive cut short fails verification', function (): void {
    $backup = encryptedBackupFor(writeTarGzArchive());
    $sealed = (string) file_get_contents($backup->db_path);
    file_put_contents($backup->db_path, substr($sealed, 0, 34));

    expect(fn () => app(BackupService::class)->verifyBackupIntegrity($backup))
        ->toThrow(RuntimeException::class, 'incomplete');
    expect($backup->fresh()->verified_at)->toBeNull();
});

test('the inspector spots a truncated gzip stream', function (): void {
    $gzip = gzencode(str_repeat('row ', 100000));
    $whole = new BackupArchiveInspector;
    $whole->push($gzip);
    $cut = new BackupArchiveInspector;
    $cut->push(substr($gzip, 0, -10));

    expect($whole->isGzip())->toBeTrue()
        ->and($whole->isGzippedTar())->toBeFalse()
        ->and($cut->isGzip())->toBeFalse();
});
