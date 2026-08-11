<?php

use App\Models\Environment;
use App\Models\Site;

test('Site::usesMariadb reflects the managed database default', function (): void {
    $site = Site::factory()->create();

    expect($site->db_driver)->toBe('mariadb')
        ->and($site->usesMariadb())->toBeTrue();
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

test('legacy sqlite state is still detectable for old records', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);

    expect($site->usesMariadb())->toBeFalse();
});

test('mariadb default migration upgrades provisioned legacy sqlite sites', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'live-site',
        'server_path' => '/var/lib/lifna/live-site',
    ]);

    $migration = include database_path('migrations/2026_08_11_000001_default_sites_to_mariadb.php');
    $migration->up();

    expect($site->fresh()->db_driver)->toBe('mariadb')
        ->and($site->fresh()->getDbRootPasswordDecrypted())->not->toBeNull()
        ->and($env->fresh()->db_name)->toBe('drupal_live_site')
        ->and($env->fresh()->db_user)->toBe('drupal_live_site')
        ->and($env->fresh()->getDbPasswordDecrypted())->not->toBeNull();
});

test('mariadb default migration upgrades unprovisioned sqlite sites', function (): void {
    $site = Site::factory()->create(['db_driver' => 'sqlite']);

    $migration = include database_path('migrations/2026_08_11_000001_default_sites_to_mariadb.php');
    $migration->up();

    expect($site->fresh()->db_driver)->toBe('mariadb');
});
