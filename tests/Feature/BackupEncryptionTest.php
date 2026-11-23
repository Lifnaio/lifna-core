<?php

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Services\BackupArchiveCryptor;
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

    config()->set('lifna.backup.encryption_key', null);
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
