<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\SiteSettingsGenerator;

test('emits redis block when redis_enabled', function () {
    $site = Site::factory()->create([
        'slug' => 'acme',
        'redis_enabled' => true,
        'solr_enabled' => false,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("redis.connection")
        ->and($out)->toContain("'lifna-acme-redis'") // generated sidecar host
        ->and($out)->toContain("cache_prefix");
});

test('omits redis block when disabled', function () {
    $site = Site::factory()->create(['redis_enabled' => false, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->not->toContain('redis.connection');
});

test('emits solr block only when both solr_enabled AND solr_addon_active', function () {
    $site = Site::factory()->create([
        'slug' => 'acme',
        'solr_enabled' => true,
        'solr_addon_active' => true,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->toContain('search_api.server.lifna_solr')
        ->and($out)->toContain("'lifna-acme-solr'");

    // Toggle off the addon flag — config must drop out (no billing → no service).
    $site->update(['solr_addon_active' => false]);
    $out2 = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out2)->not->toContain('search_api.server.lifna_solr');
});

test('platform email block uses config values', function () {
    config()->set('lifna.platform_smtp.host', 'smtp.test');
    config()->set('lifna.platform_smtp.port', 2525);
    config()->set('lifna.platform_smtp.from_address', 'noreply@test');

    $site = Site::factory()->create(['email_use_platform_relay' => true]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->toContain('Platform-managed relay')
        ->and($out)->toContain("'smtp.test'")
        ->and($out)->toContain('2525')
        ->and($out)->toContain('noreply@test');
});

test('custom SMTP block uses encrypted password from site', function () {
    $site = Site::factory()->create([
        'email_use_platform_relay' => false,
        'smtp_host' => 'custom.smtp.test',
        'smtp_port' => 587,
        'smtp_username' => 'user',
        'smtp_encryption' => 'tls',
        'smtp_from_address' => 'hi@example.com',
    ]);
    $site->smtp_password = 'plain-password';
    $site->save();

    $env = Environment::factory()->create(['site_id' => $site->id]);
    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain('Customer-supplied SMTP')
        ->and($out)->toContain('plain-password')   // generator decrypts before emitting
        ->and($out)->toContain('custom.smtp.test');
});

test('mariadb block emitted only when site uses mariadb AND env has db creds', function () {
    $site = Site::factory()->create([
        'slug' => 'acme',
        'db_driver' => 'mariadb',
        'redis_enabled' => false,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
    ]);
    $env->db_password = 'super-secret-pwd';
    $env->save();

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("'database'  => 'drupal_main'")
        ->and($out)->toContain("'username'  => 'drupal_main'")
        ->and($out)->toContain("'host'      => 'lifna-acme-db'")
        ->and($out)->toContain('super-secret-pwd');   // password decrypted into config
});

test('mariadb block omitted when site is sqlite', function () {
    $site = Site::factory()->create([
        'db_driver' => 'sqlite',
        'redis_enabled' => false,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->not->toContain('mysql')->not->toContain('lifna-' . $site->slug . '-db');
});

test('email block degrades safely when no host configured', function () {
    config()->set('lifna.platform_smtp.host', null);
    $site = Site::factory()->create(['email_use_platform_relay' => true]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->toContain('Email: not configured');
});
