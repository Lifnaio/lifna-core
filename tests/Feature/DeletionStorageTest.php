<?php

declare(strict_types=1);

use App\Models\Backup;
use App\Models\DataExportRequest;
use App\Models\DataTransfer;
use App\Models\Environment;
use App\Models\Release;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupTransferUrls;
use App\Services\DeletionService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    // Production's foreign keys take a site's rows with it, which is what used to strand its files.
    useForeignKeys(true);
    Storage::fake('s3');
    Storage::fake('releases');
    config([
        'lifna.backup.enabled' => true,
        'lifna.backup_offsite.disk' => 's3',
        'lifna.backup_offsite.prefix' => 'lifna-backups',
        'lifna.releases.disk' => 'releases',
        'lifna.releases.prefix' => 'releases',
    ]);
});

afterEach(fn () => useForeignKeys(false));

/** SQLite ignores the switch inside a transaction, and each test runs in one. */
function useForeignKeys(bool $on): void
{
    DB::rollBack();
    DB::statement('PRAGMA foreign_keys = ' . ($on ? 'ON' : 'OFF'));
    DB::beginTransaction();
}

function siteWithStoredFiles(string $slug = 'acme', ?User $owner = null): Site
{
    $site = Site::factory()->create(['slug' => $slug, 'status' => 'active', 'user_id' => ($owner ?? User::factory()->create())->id]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    storedBackup($site, $env, ['archive_checksums' => ['db' => 'a']]);
    $removedByCustomer = storedBackup($site, $env);
    $removedByCustomer->delete();
    storedBackup($site, $env, ['status' => 'failed']);

    storedExport($site, $env, $site->user);

    $transfer = DataTransfer::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'direction' => DataTransfer::PUSH, 'status' => 'uploading',
        'disk' => 's3', 'archives' => [], 'expires_at' => now()->addDay(),
    ]);
    $path = "lifna-transfers/{$transfer->ulid}/db.sql.gz";
    $transfer->update(['archives' => ['db' => ['path' => $path, 'upload_id' => null]]]);
    Storage::disk('s3')->put($path, 'copy');

    $release = Release::factory()->create(['site_id' => $site->id, 'status' => 'published', 'storage_disk' => 'releases']);
    $release->update(['artifact_path' => "releases/{$site->id}/{$release->uid}.tar.gz"]);
    foreach (array_filter([$release->artifact_path, $release->manifestPath(), $release->signaturePath()]) as $file) {
        Storage::disk('releases')->put($file, 'code');
    }

    return $site;
}

function storedBackup(Site $site, Environment $env, array $attributes = []): Backup
{
    $backup = $site->backups()->create([
        'environment_id' => $env->id, 'type' => 'automated', 'status' => 'complete', 'storage_disk' => 's3', 'offsite_status' => 'complete', ...$attributes,
    ]);
    $paths = [];
    foreach (['db', 'files'] as $kind) {
        $paths[$kind] = "lifna-backups/{$site->slug}/{$env->slug}/{$backup->id}/{$kind}/{$kind}_20261201020000.gz.enc";
        Storage::disk('s3')->put($paths[$kind], 'sealed');
    }
    $backup->update(['offsite_paths' => $paths]);

    return $backup;
}

function storedExport(Site $site, Environment $env, User $user): DataExportRequest
{
    $path = "lifna-exports/{$site->id}/export-" . Str::random(8) . '.encrypted';
    Storage::disk('s3')->put($path, 'export');

    return DataExportRequest::create([
        'user_id' => $user->id, 'site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'site_db', 'status' => 'ready',
        'storage_disk' => 's3', 'file_path' => $path, 'expires_at' => now()->addDays(7),
    ]);
}

/** A disk that reads normally but refuses to delete, the way one without throw reports it. */
function refuseDeletes(string $disk = 's3'): void
{
    $real = Storage::disk($disk);
    Storage::set($disk, new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
    {
        public function delete($paths): bool
        {
            return false;
        }
    });
}

test('deleting a site removes its backups, exports, DDEV copies and releases from storage', function (): void {
    $site = siteWithStoredFiles();
    $other = siteWithStoredFiles('atlas');
    $keptFiles = array_values(array_filter(Storage::disk('s3')->allFiles(), fn (string $file): bool => str_contains($file, '/atlas/') || str_contains($file, "lifna-exports/{$other->id}/")));
    expect((int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys)->toBe(1);
    $service = app(DeletionService::class);

    $request = $service->requestSiteDeletion($site->user, $site);
    $service->processSiteDeletion($request);

    expect($request->fresh()->status)->toBe('completed')
        ->and($request->fresh()->processing_log)->toContain('3 backup(s), 1 export(s), 1 DDEV transfer(s), 1 release(s)')
        ->and(Site::withTrashed()->find($site->id))->toBeNull()
        ->and(Storage::disk('s3')->allFiles('lifna-backups/acme'))->toBe([])
        ->and(Storage::disk('s3')->allFiles("lifna-exports/{$site->id}"))->toBe([])
        ->and(Storage::disk('s3')->allFiles('lifna-transfers'))->toHaveCount(1)
        ->and(Storage::disk('releases')->allFiles("releases/{$site->id}"))->toBe([])
        ->and(Storage::disk('releases')->allFiles("releases/{$other->id}"))->not->toBe([])
        ->and($keptFiles)->toHaveCount(7);
    Storage::disk('s3')->assertExists($keptFiles);
});

test('an unfinished DDEV upload is abandoned when its site is deleted', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->for($site)->create();
    DataTransfer::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'direction' => DataTransfer::PUSH, 'status' => 'uploading', 'disk' => 's3',
        'archives' => ['db' => ['path' => 'lifna-transfers/x/db.sql.gz', 'upload_id' => 'upload-1']], 'expires_at' => now()->addDay(),
    ]);
    $this->mock(BackupTransferUrls::class)->shouldReceive('abandonParts')->once()->with('s3', 'lifna-transfers/x/db.sql.gz', 'upload-1');
    $service = app(DeletionService::class);

    $request = $service->requestSiteDeletion($site->user, $site);
    $service->processSiteDeletion($request);

    expect($request->fresh()->status)->toBe('completed');
});

test('a site is kept when storage refuses, and the deletion works once storage does', function (): void {
    $site = siteWithStoredFiles();
    $files = Storage::disk('s3')->allFiles('lifna-backups/acme');
    $service = app(DeletionService::class);
    $working = Storage::disk('s3');
    refuseDeletes();

    $request = $service->requestSiteDeletion($site->user, $site);
    $service->processSiteDeletion($request);

    expect($request->fresh()->status)->toBe('failed')
        ->and($request->fresh()->processing_log)->toContain('could not be deleted from storage')
        ->and(Site::find($site->id))->not->toBeNull()
        ->and(Backup::withTrashed()->where('site_id', $site->id)->whereNull('deleted_at_storage')->count())->toBe(3)
        ->and(Storage::disk('s3')->allFiles('lifna-backups/acme'))->toBe($files);

    Storage::set('s3', $working);
    $retry = $service->requestSiteDeletion($site->user, $site);
    $service->processSiteDeletion($retry);

    expect($retry->fresh()->status)->toBe('completed')
        ->and(Storage::disk('s3')->allFiles())->toBe([])
        ->and(Site::withTrashed()->find($site->id))->toBeNull();
});

test('deleting an account removes the files of all its sites and its exports of other sites', function (): void {
    $user = User::factory()->create();
    siteWithStoredFiles('acme', $user);
    siteWithStoredFiles('acme-old', $user)->delete();
    $shared = Site::factory()->create(['slug' => 'shared']);
    $sharedEnv = Environment::factory()->for($shared)->create();
    storedExport($shared, $sharedEnv, $user);
    $ownersExport = storedExport($shared, $sharedEnv, $shared->user);
    $service = app(DeletionService::class);

    $service->processAccountDeletion($service->requestAccountDeletion($user));

    expect(User::withTrashed()->find($user->id))->toBeNull()
        ->and(Storage::disk('s3')->allFiles())->toBe([$ownersExport->file_path])
        ->and(Storage::disk('releases')->allFiles())->toBe([]);
});

test('an account is kept when one of its sites could not be deleted', function (): void {
    $user = User::factory()->create(['email' => 'owner@acme.example']);
    $site = siteWithStoredFiles('acme', $user);
    refuseDeletes();
    $service = app(DeletionService::class);

    $request = $service->requestAccountDeletion($user);
    $service->processAccountDeletion($request);

    expect($request->fresh()->status)->toBe('failed')
        ->and($request->fresh()->processing_log)->toContain('Site acme could not be deleted')
        ->and($user->fresh()->email)->toBe('owner@acme.example')
        ->and(Site::find($site->id))->not->toBeNull();
});

test('leftover archives are listed without deleting anything', function (): void {
    $site = siteWithStoredFiles();
    $env = $site->environments()->first();
    $running = $site->backups()->create(['environment_id' => $env->id, 'type' => 'automated', 'status' => 'running', 'storage_disk' => 'local']);
    Storage::disk('s3')->put("lifna-backups/acme/main/{$running->id}/db/db_20261201020000.sql.gz.enc", 'arriving');
    Storage::disk('s3')->put('lifna-backups/control-plane/4/lifna.sql.gz.enc', 'platform');

    $this->artisan('lifna:leftover-archives')->expectsOutput('No leftover archives found.')->assertSuccessful();

    Storage::disk('s3')->put('lifna-backups/gone/main/900/db/db_20261201020000.sql.gz.enc', 'sealed');
    Storage::disk('s3')->put('lifna-backups/gone/main/900/files/files_20261201020000.tar.gz.enc', 'sealed');
    Storage::disk('s3')->put('lifna-backups/acme/main/901/db/db_20261201020000.sql.gz.enc', 'sealed');
    Storage::disk('s3')->put('lifna-exports/9000/export-1-abc.encrypted', 'export');
    Storage::disk('s3')->put('lifna-transfers/01gone/db.sql.gz', 'copy');
    Storage::disk('releases')->put('releases/9000/01gone.tar.gz', 'code');
    $before = Storage::disk('s3')->allFiles();
    $today = now()->toDateString();

    $this->artisan('lifna:leftover-archives')
        ->expectsTable(['Type', 'Site', 'Site still in Lifna', 'Files', 'Size', 'Oldest', 'Newest'], [
            ['backup', 'acme', 'yes', 1, '6 B', $today, $today],
            ['backup', 'gone', 'no', 2, '12 B', $today, $today],
            ['export', 'site #9000', 'no', 1, '6 B', $today, $today],
            ['DDEV copy', 'unknown', 'unknown', 1, '4 B', $today, $today],
            ['release', 'site #9000', 'no', 1, '4 B', $today, $today],
        ])
        ->expectsOutput('6 leftover file(s), 32 B in total. Nothing was deleted.')
        ->assertSuccessful();
    $this->artisan('lifna:leftover-archives --files')
        ->expectsOutputToContain('lifna-backups/gone/main/900/files/files_20261201020000.tar.gz.enc')
        ->assertSuccessful();

    expect(Storage::disk('s3')->allFiles())->toBe($before);
});
