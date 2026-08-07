<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\BackupService;
use App\Services\DatabasePromotionService;
use App\Services\SiteProvisioningService;

test('Site::usesMariadb reflects the db_driver column', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);
    expect($site->usesMariadb())->toBeFalse();

    $site->update(['db_driver' => 'mariadb']);
    expect($site->fresh()->usesMariadb())->toBeTrue();
});

test('Site db_root_password round-trips through Crypt', function (): void {
    $site = Site::factory()->create();
    $site->db_root_password = 'super-secret-root-pwd';
    $site->save();

    $raw = DB::table('sites')->where('id', $site->id)->value('db_root_password');
    expect($raw)->not->toContain('super-secret-root-pwd');         // encrypted at rest
    expect($site->fresh()->getDbRootPasswordDecrypted())->toBe('super-secret-root-pwd');
});

test('Environment db_password round-trips through Crypt', function (): void {
    $env = Environment::factory()->create();
    $env->db_password = 'env-specific-pwd';
    $env->save();

    expect(DB::table('environments')->where('id', $env->id)->value('db_password'))
        ->not->toContain('env-specific-pwd');
    expect($env->fresh()->getDbPasswordDecrypted())->toBe('env-specific-pwd');
});

test('Site/Environment decrypted getters return null when no value stored', function (): void {
    $site = Site::factory()->create();
    expect($site->getDbRootPasswordDecrypted())->toBeNull();

    $env = Environment::factory()->create();
    expect($env->getDbPasswordDecrypted())->toBeNull();
});

test('promoteToMariadb is a no-op when site is already on MariaDB', function (): void {
    $site = Site::factory()->create(['db_driver' => 'mariadb']);

    // Real services bound — but the short-circuit means none of them run.
    $svc = new DatabasePromotionService(
        app(SiteProvisioningService::class),
        app(BackupService::class),
    );

    $result = $svc->promoteToMariadb($site);
    expect($result['success'])->toBeTrue();
    expect($result['output'])->toContain('Already on MariaDB');
});

test('promoteToMariadb flips db_driver and runs the copy when backup + copy succeed', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);
    Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'type' => 'production',
        'server_path' => '/fake/path',                  // makes the env eligible
    ]);

    // Stub the backup service so we don't actually try to dump SQLite. Use a
    // partial mock on the promotion service to bypass the docker-exec data-copy
    // step (the orchestration is what's under test, not the docker pipeline).
    $backups = Mockery::mock(BackupService::class);
    $backups->shouldReceive('createPreSyncBackup')->andReturn(new App\Models\Backup);

    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('resolveSqliteDatabasePath')->once()->andReturn([
        'success' => true,
        'path' => '/var/www/html/web/sites/default/files/.ht.sqlite',
        'output' => '',
        'exit_code' => 0,
    ]);
    $provisioner->shouldReceive('createEnvironment')->twice()->andReturn(true);

    $svc = Mockery::mock(DatabasePromotionService::class, [
        $provisioner,
        $backups,
    ])->makePartial()->shouldAllowMockingProtectedMethods();
    $svc->shouldReceive('copySqliteToMariadb')
        ->withArgs(fn (Site $copySite, Environment $copyEnv, string $sqlitePath): bool => $copySite->is($site)
            && $copyEnv->slug === 'main'
            && $sqlitePath === '/var/www/html/web/sites/default/files/.ht.sqlite')
        ->andReturn(['success' => true, 'output' => '[main] OK']);

    $result = $svc->promoteToMariadb($site);

    expect($result['success'])->toBeTrue();
    expect($site->fresh()->db_driver)->toBe('mariadb');
});

test('promoteToMariadb auto-reverts to SQLite when the copy fails', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);
    Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'server_path' => '/fake/path',
    ]);

    $backups = Mockery::mock(BackupService::class);
    $backups->shouldReceive('createPreSyncBackup')->andReturn(new App\Models\Backup);

    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('resolveSqliteDatabasePath')->once()->andReturn([
        'success' => true,
        'path' => '/var/www/html/db/drupal.sqlite',
        'output' => '',
        'exit_code' => 0,
    ]);
    $provisioner->shouldReceive('createEnvironment')->twice()->andReturn(true);

    $svc = Mockery::mock(DatabasePromotionService::class, [
        $provisioner,
        $backups,
    ])->makePartial()->shouldAllowMockingProtectedMethods();
    $svc->shouldReceive('copySqliteToMariadb')->andReturn(['success' => false, 'output' => '[main] sqlite3mysql exploded']);

    $result = $svc->promoteToMariadb($site);

    expect($result['success'])->toBeFalse();
    expect($result['output'])->toContain('reverting site to SQLite');
    // db_driver MUST be back at sqlite — promotion failed and the auto-revert
    // is the contract the UI relies on to keep the site online.
    expect($site->fresh()->db_driver)->toBe('sqlite');
});

test('promoteToMariadb skips envs without server_path (seeded demo data)', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);
    // Two envs: one provisioned, one seeded-only (no server_path).
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main',    'server_path' => '/fake/path']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'develop', 'server_path' => null]);

    $backups = Mockery::mock(BackupService::class);
    $backups->shouldReceive('createPreSyncBackup')->once()->andReturn(new App\Models\Backup);

    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('resolveSqliteDatabasePath')->once()->andReturn([
        'success' => true,
        'path' => '/var/www/html/db/drupal.sqlite',
        'output' => '',
        'exit_code' => 0,
    ]);
    $provisioner->shouldReceive('createEnvironment')->twice()->andReturn(true);

    $svc = Mockery::mock(DatabasePromotionService::class, [
        $provisioner,
        $backups,
    ])->makePartial()->shouldAllowMockingProtectedMethods();
    $svc->shouldReceive('copySqliteToMariadb')->once()->andReturn(['success' => true, 'output' => 'ok']);

    $result = $svc->promoteToMariadb($site);

    expect($result['success'])->toBeTrue();
    // Mockery's ->once() expectations on createPreSyncBackup + copySqliteToMariadb
    // assert that only the server_path-bearing env was touched.
});

test('promoteToMariadb leaves the site on SQLite when no live database file can be found', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);
    Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'server_path' => '/fake/path',
    ]);

    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('resolveSqliteDatabasePath')->once()->andReturn([
        'success' => false,
        'output' => 'No SQLite database file was found for main.',
        'exit_code' => 1,
    ]);

    $backups = Mockery::mock(BackupService::class);
    $backups->shouldNotReceive('createPreSyncBackup');

    $result = (new DatabasePromotionService($provisioner, $backups))->promoteToMariadb($site);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('SQLite database not found')
        ->and($site->fresh()->db_driver)->toBe('sqlite');
});
