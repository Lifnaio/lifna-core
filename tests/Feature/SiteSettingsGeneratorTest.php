<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\SiteSendingDomain;
use App\Services\SiteSettingsGenerator;

test('emits redis block when redis_enabled', function (): void {
    $site = Site::factory()->create([
        'slug' => 'acme',
        'redis_enabled' => true,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain('redis.connection')
        ->and($out)->toContain("'lifna-acme-redis'") // generated sidecar host
        ->and($out)->toContain('cache_prefix');
});

test('valkey only becomes the cache once the redis module is in the code', function (bool $hasModule): void {
    $site = Site::factory()->create(['slug' => 'acme', 'redis_enabled' => true, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $generated = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    $block = substr($generated, (int) strpos($generated, '// --- Redis'));
    $block = substr($block, 0, (int) strpos($block, "\n// ---", 5));

    $app_root = sys_get_temp_dir() . '/lifna-redis-' . bin2hex(random_bytes(4));
    mkdir($app_root . '/modules/contrib/redis/src', 0755, true);
    if ($hasModule) {
        touch($app_root . '/modules/contrib/redis/redis.services.yml');
    }
    $class_loader = new Composer\Autoload\ClassLoader;
    $settings = [];
    eval($block);

    expect($settings['redis.connection']['host'])->toBe('lifna-acme-redis')
        ->and($settings['cache']['default'] ?? null)->toBe($hasModule ? 'cache.backend.redis' : null)
        ->and($settings['container_yamls'] ?? [])->toBe($hasModule ? [$app_root . '/modules/contrib/redis/redis.services.yml'] : [])
        ->and(array_keys($class_loader->getPrefixesPsr4()))->toBe($hasModule ? ['Drupal\\redis\\'] : []);
    Illuminate\Support\Facades\File::deleteDirectory($app_root);
})->with(['module present' => true, 'module missing' => false])->skip(! extension_loaded('redis'), 'Needs the redis extension, as the site containers have.');

test('omits redis block when disabled', function (): void {
    $site = Site::factory()->create(['redis_enabled' => false, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->not->toContain('redis.connection');
});

test('emits runtime essentials for restored settings files', function (): void {

    $site = Site::factory()->create([
        'slug' => 'acme',
        'custom_domain' => 'example.com',
        'redis_enabled' => false,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'url' => 'https://acme.lifna.site',
    ]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$settings['hash_salt']")
        ->and($out)->toContain("\$settings['trusted_host_patterns']")
        ->and($out)->toContain('^acme\\\\.lifna\\\\.site$')
        ->and($out)->toContain('^example\\\\.com$')
        ->and($out)->toContain('^localhost$');
});

test('runtime essentials repair blank imported hash salts', function (): void {

    $site = Site::factory()->create([
        'slug' => 'canvas',
        'redis_enabled' => false,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $php = substr((new SiteSettingsGenerator)->generate($env->fresh()->load('site')), strlen("<?php\n"));

    $settings = ['hash_salt' => ''];
    $databases = [];
    $config = [];
    eval($php);

    expect($settings['hash_salt'])->not->toBe('');

    $settings = ['hash_salt' => 'custom-salt'];
    $databases = [];
    $config = [];
    eval($php);

    expect($settings['hash_salt'])->toBe('custom-salt');
});

test('runtime essentials trust forwarded HTTPS for tenant proxies', function (): void {
    $site = Site::factory()->create(['email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)
        ->toContain("\$settings['reverse_proxy'] = true")
        ->toContain("\$settings['reverse_proxy_trusted_headers'] = 30")
        ->toContain("\$_SERVER['HTTPS'] = 'on'")
        ->toContain("\$_SERVER['SERVER_PORT'] = '443'")
        ->not->toContain(Symfony\Component\HttpFoundation\Request::class);
});

test('does not emit managed solr config', function (): void {
    $site = Site::factory()->create(['email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->not->toContain('search_api.server.lifna_solr');
});

test('platform email block uses config values', function (): void {
    config()->set('lifna.platform_smtp.host', 'smtp.test');
    config()->set('lifna.platform_smtp.port', 2525);
    config()->set('lifna.platform_smtp.from_address', 'noreply@test');

    $site = Site::factory()->create(['email_use_platform_relay' => true]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->toContain('Platform-managed relay')
        ->and($out)->toContain('smtp.test')
        ->and($out)->toContain('2525')
        ->and($out)->toContain("\$config['system.mail']['mailer_dsn']")
        ->and($out)->toContain("'host' => 'smtp.test'")
        ->and($out)->toContain("'port' => 2525")
        ->and($out)->toContain('noreply@test');
});

test('platform email block sends as a verified sending domain with the site\'s own key', function (): void {
    config()->set('lifna.platform_smtp.host', 'smtp.resend.com');
    config()->set('lifna.platform_smtp.port', 587);
    config()->set('lifna.platform_smtp.username', 'resend');
    config()->set('lifna.platform_smtp.password', 're_shared');
    config()->set('lifna.platform_smtp.encryption', 'tls');
    config()->set('lifna.platform_smtp.from_address', 'noreply@lifna.io');

    $site = Site::factory()->create([
        'email_use_platform_relay' => true,
        'relay_from_address' => 'info@mail.juniperlane.example',
        'relay_from_name' => 'Juniper Lane',
        'resend_api_key' => 're_site:key',
    ]);
    $domain = SiteSendingDomain::factory()->verified()->for($site)->create(['domain' => 'mail.juniperlane.example']);
    $site->update(['sending_domain_id' => $domain->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain('Platform-managed relay')
        ->and($out)->toContain("'smtp://resend:re_site%3Akey@smtp.resend.com:587'")
        ->and($out)->toContain("'scheme' => 'smtp'")
        ->and($out)->toContain("'host' => 'smtp.resend.com'")
        ->and($out)->toContain("'user' => 'resend'")
        ->and($out)->toContain("'password' => 're_site:key'")
        ->and($out)->toContain("'port' => 587")
        ->and($out)->toContain("['plugin'] = 'dsn'")
        ->and($out)->toContain("\$config['mailsystem.settings']['defaults']['sender'] = 'symfony_mailer'")
        ->and($out)->toContain("\$config['mailsystem.settings']['modules']['webform']['none']['sender'] = 'symfony_mailer'")
        ->and($out)->toContain("\$config['system.site']['mail'] = 'info@mail.juniperlane.example'")
        ->and($out)->not->toContain('re_shared')
        ->and($out)->not->toContain("\$config['system.site']['name']")
        ->and($out)->not->toContain("['configuration']['encryption']")
        ->and($out)->not->toContain('Customer-supplied SMTP');
});

test('platform email block falls back until the sending domain verifies', function (): void {
    config()->set('lifna.platform_smtp.from_address', 'noreply@lifna.test');

    $site = Site::factory()->create([
        'email_use_platform_relay' => true,
        'relay_from_address' => 'info@mail.juniperlane.example',
    ]);
    $domain = SiteSendingDomain::factory()->for($site)->create(['domain' => 'mail.juniperlane.example', 'status' => 'pending']);
    $site->update(['sending_domain_id' => $domain->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$config['system.site']['mail'] = 'noreply@lifna.test'")
        ->and($out)->not->toContain('info@mail.juniperlane.example');
});

test('platform relay uses a live fallback only for sites with a live domain', function (bool $verified, ?string $legacyDomain, string $expected): void {
    config()->set('lifna.platform_smtp.from_address', 'noreply@lifna.test');

    $site = Site::factory()->create([
        'email_use_platform_relay' => true,
        'custom_domain' => $legacyDomain,
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'emilylevy.co.uk',
        'verified' => $verified,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$config['system.site']['mail'] = '{$expected}'");
})->with([
    'live domain' => [true, null, 'noreply@lifna.io'],
    'unverified domain' => [false, null, 'noreply@lifna.test'],
    'legacy live domain' => [false, 'emilylevy.co.uk', 'noreply@lifna.io'],
]);

test('custom SMTP block uses encrypted password from site', function (): void {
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
        ->and($out)->toContain('smtp://user:plain-password@custom.smtp.test:587');
});

test('email settings preserve the Drupal site name without adding an override', function (bool $platformRelay, array $siteConfig): void {
    config()->set('lifna.platform_smtp.host', 'smtp.test');
    config()->set('lifna.platform_smtp.from_name', 'Lifna');

    $site = Site::factory()->create([
        'email_sending_enabled' => true,
        'email_use_platform_relay' => $platformRelay,
        'smtp_host' => 'custom.smtp.test',
        'smtp_from_name' => 'SMTP sender name',
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $php = substr((new SiteSettingsGenerator)->generate($env->fresh()->load('site')), strlen("<?php\n"));
    $config = ['system.site' => $siteConfig];

    eval($php);

    expect(array_key_exists('name', $config['system.site']))->toBe(array_key_exists('name', $siteConfig))
        ->and($config['system.site']['name'] ?? null)->toBe($siteConfig['name'] ?? null)
        ->and($config['system.mail']['interface']['default'])->toBe('symfony_mailer');
})->with([true, false])->with([
    'database-managed name' => [[]],
    'project override' => [['name' => 'Customer site']],
    'intentionally empty name' => [['name' => '']],
]);

test('disabled email uses Drupal test mail collector', function (): void {
    $site = Site::factory()->create([
        'email_sending_enabled' => false,
        'email_use_platform_relay' => true,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain('Email disabled')
        ->and($out)->toContain("\$settings['lifna_email_sending_enabled'] = false")
        ->and($out)->toContain("'test_mail_collector'")
        ->and($out)->not->toContain('symfony_mailer');
});

test('site access control settings are emitted', function (): void {
    $site = Site::factory()->create([
        'hide_from_search_engines' => true,
        'access_allowed_ips' => ['203.0.113.10', '198.51.100.0/24'],
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$settings['lifna_hide_from_search_engines'] = true")
        ->and($out)->toContain("\$settings['lifna_access_allowed_ips']")
        ->and($out)->toContain('203.0.113.10')
        ->and($out)->toContain('198.51.100.0/24');
});

test('bunny cdn purge settings are emitted for tenant integration', function (): void {
    config()->set('app.url', 'https://app.lifna.test');

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$settings['lifna_cdn']['enabled'] = true")
        ->and($out)->toContain("\$settings['lifna_cdn']['provider'] = 'bunny'")
        ->and($out)->toContain('demo.b-cdn.net')
        ->and($out)->toContain("https://app.lifna.test/api/lifna/v1/sites/{$site->id}/cdn/purge")
        ->and($out)->toContain($site->cdnPurgeToken())
        ->and($out)->toContain("\$settings['trusted_host_patterns']");
});

test('production behind bunny sends a public page max-age once the pull zone is ready', function (): void {
    config()->set('lifna.bunny.page_max_age', 3600);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
        'email_use_platform_relay' => false,
    ]);
    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'preview', 'name' => 'Preview']);
    $line = "\$config['system.performance']['cache']['page']['max_age'] = 3600;";

    expect((new SiteSettingsGenerator)->generate($production->fresh()->load('site')))->not->toContain($line);

    $site->update(['bunny_cache_defaults_at' => now()]);

    expect((new SiteSettingsGenerator)->generate($production->fresh()->load('site')))->toContain($line)
        ->and((new SiteSettingsGenerator)->generate($preview->fresh()->load('site')))->not->toContain($line);

    config()->set('lifna.bunny.page_max_age', 0);

    expect((new SiteSettingsGenerator)->generate($production->fresh()->load('site')))->not->toContain('max_age');
});

test('mariadb block emitted only when site uses mariadb AND env has db creds', function (): void {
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

    $databases = [];
    $block = substr($out, (int) strpos($out, '// --- MariaDB'));
    eval(substr($block, 0, (int) strpos($block, "\n// ---", 5)));

    expect($databases['default']['default']['init_commands'])
        ->toBe(['isolation_level' => 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED']);
});

test('class locations are never cached in APCu, unless the project asks for it', function (string $preset, bool $expected): void {
    $site = Site::factory()->create(['slug' => 'acme', 'redis_enabled' => false, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    $block = substr($out, (int) strpos($out, '// --- Runtime essentials'));

    $settings = [];
    eval($preset . substr($block, 0, (int) strpos($block, "\n// ---", 5)));

    expect($settings['class_loader_auto_detect'])->toBe($expected);
})->with([
    'default' => ['', false],
    'project opted in' => ['$settings["class_loader_auto_detect"] = true;', true],
]);

test('mariadb block omitted when site is sqlite', function (): void {
    $site = Site::factory()->create([
        'db_driver' => 'sqlite',
        'redis_enabled' => false,
        'email_use_platform_relay' => false,
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->not->toContain('mysql')->not->toContain('lifna-' . $site->slug . '-db');
});

test('email block degrades safely when no host configured', function (): void {
    config()->set('lifna.platform_smtp.host');
    $site = Site::factory()->create(['email_use_platform_relay' => true]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->toContain('Email: not configured');
});

test('settings give the Drupal installer a config sync directory without overriding a project one', function (?string $existing, string $expected): void {
    $site = Site::factory()->create(['email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $file = tempnam(sys_get_temp_dir(), 'lifna-settings-');
    file_put_contents($file, (new SiteSettingsGenerator)->generate($env->fresh()->load('site')));

    $preset = $existing === null ? '' : '$settings["config_sync_directory"] = ' . var_export($existing, true) . ';';
    $process = new Symfony\Component\Process\Process([
        PHP_BINARY, '-r', '$settings = []; $config = []; $databases = []; ' . $preset . ' include ' . var_export($file, true) . '; echo $settings["config_sync_directory"];',
    ]);
    $process->mustRun();
    unlink($file);

    expect($process->getOutput())->toBe($expected);
})->with([
    'unset' => [null, '../config/sync'],
    'empty' => ['', '../config/sync'],
    'project value kept' => ['../config/default', '../config/default'],
]);

test('runner and provisioner create the default config sync directory', function (): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $provisioner = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($entrypoint)->toContain('mkdir -p "${DRUPAL_DOCROOT}/../config/sync"')
        ->and($provisioner)->toContain("'mkdir', '-p', \"{\$docroot}/../config/sync\"");
});
