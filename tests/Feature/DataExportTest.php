<?php

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DataExportService;
use App\Services\EncryptedExportStream;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

test('real export component streams producer output directly to its consumer', function (): void {
    $fakeDocker = storage_path('framework/testing/export-producer-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, "#!/bin/sh\nprintf 'streamed fixture'\n");
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);
    $site = Site::factory()->create();
    $environment = Environment::factory()->for($site)->create();
    $received = '';
    try {
        $result = (new RealSiteProvisioningService)->streamExportComponent($environment, 'code', function (string $chunk) use (&$received): void {
            $received .= $chunk;
        });
        expect($result['success'])->toBeTrue()->and($received)->toBe('streamed fixture');
    } finally {
        File::delete($fakeDocker);
    }
});

test('database export supplies its password through stdin rather than command arguments', function (): void {
    $fakeDocker = storage_path('framework/testing/export-db-producer-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/bin/sh
case "$*" in *fixture-secret*) exit 1 ;; esac
IFS= read -r password
[ "$password" = 'fixture-secret' ] || exit 2
printf 'database fixture'
SH);
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);
    $site = Site::factory()->create(['db_driver' => 'mariadb']);
    $environment = Environment::factory()->for($site)->create(['db_name' => 'site_db', 'db_user' => 'site_user', 'db_password' => 'fixture-secret']);
    $received = '';
    try {
        $result = (new RealSiteProvisioningService)->streamExportComponent($environment, 'database', function (string $chunk) use (&$received): void {
            $received .= $chunk;
        });
        expect($result['success'])->toBeTrue()->and($received)->toBe('database fixture');
    } finally {
        File::delete($fakeDocker);
    }
});

test('only one export per site may be pending or processing', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create();
    $service = app(DataExportService::class);
    $service->createExport($user, $site, $environment, 'site_db');

    expect(fn () => $service->createExport($user, $site, $environment, 'site_files'))
        ->toThrow(ValidationException::class);
    Queue::assertPushed(App\Jobs\PrepareDataExportJob::class, 1);
});

test('stalled exports are failed and encrypted partial files are removed', function (): void {
    Queue::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create();
    try {
        $service = app(DataExportService::class);
        $export = $service->createExport($user, $site, $environment, 'site_db');
        $directory = $exportsPath . '/' . $site->id;
        File::ensureDirectoryExists($directory);
        $path = $directory . '/export-' . $export->id . '-fixture.part';
        file_put_contents($path, 'encrypted fixture');
        DataExportRequest::whereKey($export->id)->update(['updated_at' => now()->subHours(3)]);

        $service->expireOldExports();
        expect($export->fresh()->status)->toBe('failed')->and(file_exists($path))->toBeFalse();
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('queued exports do not run after the requester loses access', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create();
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldNotReceive('streamExportComponent');
    $service = new DataExportService($provisioner);
    $export = $service->createExport($user, $site, $environment, 'site_db');
    $site->update(['user_id' => User::factory()->create()->id]);

    $service->runExport($export);
    expect($export->fresh()->status)->toBe('failed');
});

test('export access requires both the requester and current site permission', function (): void {
    $requester = User::factory()->create();
    $other = User::factory()->create();
    $site = Site::factory()->for($requester)->create();
    $environment = Environment::factory()->for($site)->create();
    $export = DataExportRequest::create([
        'user_id' => $requester->id,
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'type' => 'site_db',
        'status' => 'ready',
        'expires_at' => now()->addHour(),
    ]);

    $this->actingAs($other)->get(route('exports.show', $export))->assertForbidden();
    $this->actingAs($other)->get($export->downloadUrl())->assertForbidden();
    $site->update(['user_id' => $other->id]);
    $this->actingAs($requester)->get(route('exports.show', $export))->assertForbidden();
    $this->actingAs($requester)->get($export->downloadUrl())->assertForbidden();
});

test('export download signatures expire independently of export retention', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create();
    $export = DataExportRequest::create([
        'user_id' => $user->id,
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'type' => 'site_db',
        'status' => 'ready',
        'expires_at' => now()->addDays(7),
    ]);
    $url = $export->downloadUrl();

    $this->travel(11)->minutes();
    $this->actingAs($user)->get($url)->assertForbidden();
});

test('queued database exports are encrypted at rest and download only to the authorized requester', function (): void {
    Queue::fake();
    Notification::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create(['status' => 'active']);
    try {
        $service = app(DataExportService::class);
        $export = $service->createExport($user, $site, $environment, 'site_db');
        $service->runExport($export);
        $export->refresh();

        expect($export->status)->toBe('ready')
            ->and(file_get_contents($export->file_path))->not->toContain('[MOCK database EXPORT]')
            ->and($export->encrypted_key)->not->toContain(base64_encode((string) $export->getExportKeyDecrypted()));
        $response = $this->actingAs($user)->get($export->downloadUrl())->assertOk();
        expect($response->streamedContent())->toContain('[MOCK database EXPORT]');
        $this->actingAs(User::factory()->create())->get($export->downloadUrl())->assertForbidden();
        Notification::assertSentTo($user, App\Notifications\DataExportReadyNotification::class);
        $this->actingAs($user)->get(route('exports.create', $site->slug))->assertSee('Export history');
        $this->actingAs($user)->delete(route('exports.destroy', $export))->assertRedirect(route('exports.create', $site->slug));
        expect(file_exists($export->file_path))->toBeFalse();
        $this->assertDatabaseMissing('data_export_requests', ['id' => $export->id]);
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('failed full site export removes temporary database files', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('streamExportComponent')->once()->withArgs(function ($env, $type, $write): bool {
        $write('sensitive database fixture');

        return $type === 'database';
    })->andReturnUsing(fn (): array => ['success' => true]);
    $provisioner->shouldReceive('streamExportComponent')->once()->withArgs(fn ($env, $type): bool => $type === 'files')->andReturn(['success' => false, 'output' => 'failed']);

    Queue::fake();
    $service = new DataExportService($provisioner);
    $export = $service->createExport($user, $site, $environment, 'full_site');
    $service->runExport($export);
    $export->refresh();

    expect($export->status)->toBe('failed')
        ->and(File::allFiles($exportsPath . '/' . $site->id))->toBeEmpty();
    File::deleteDirectory($exportsPath);
});

test('local dev kit export bundles DDEV and agent setup files', function (): void {
    Queue::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    $extractPath = storage_path('framework/testing/local-dev-kit-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);

    $user = User::factory()->create();
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'name' => 'Dream Site',
        'slug' => 'dream-site',
        'git_remote_url' => 'git@github.com:agency/dream-site.git',
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
        'php_version' => '8.4',
        'drupal_version' => '11.1.0',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Production',
        'slug' => 'main',
        'branch' => 'main',
    ]);

    try {
        $service = app(DataExportService::class);
        $export = $service->createExport($user, $site, $env, 'local_dev_kit');
        $service->runExport($export);
        $export->refresh();

        expect($export->status)->toBe('ready')
            ->and($export->type)->toBe('local_dev_kit')
            ->and($export->file_path)->toEndWith('.encrypted');

        File::makeDirectory($extractPath, 0755, true);
        $archivePath = $extractPath . '/archive.tar.gz';
        $input = fopen($export->file_path, 'rb');
        $output = fopen($archivePath, 'wb');
        app(EncryptedExportStream::class)->decrypt($input, $output, $export->getExportKeyDecrypted());
        fclose($input);
        fclose($output);
        (new Process(['tar', '-xzf', $archivePath, '-C', $extractPath]))->mustRun();

        $ddev = file_get_contents($extractPath . '/.ddev/config.yaml');
        $manifest = json_decode(file_get_contents($extractPath . '/.lifna/environment.json'), true);
        $provider = file_get_contents($extractPath . '/.ddev/providers/lifna.yaml');
        $ddevCommand = file_get_contents($extractPath . '/.ddev/commands/host/lifna');
        $ddevCommandPath = $extractPath . '/.ddev/commands/host/lifna';
        $client = file_get_contents($extractPath . '/.ddev/lifna/client.sh');
        $claude = file_get_contents($extractPath . '/CLAUDE.md');
        $agents = file_get_contents($extractPath . '/AGENTS.md');
        $setup = file_get_contents($extractPath . '/lifna-local-setup.sh');
        $readme = file_get_contents($extractPath . '/README.md');

        expect($ddev)
            ->toContain('name: dream-site')
            ->toContain('type: drupal11')
            ->toContain('php_version:')
            ->toContain('8.4')
            ->toContain('LIFNA_SITE=dream-site')
            ->toContain('LIFNA_ENVIRONMENT=main')
            ->and($manifest['generated_by'])->toBe('lifna')
            ->and($manifest['lifna']['base_url'])->toBe(config('app.url'))
            ->and($manifest['site']['slug'])->toBe('dream-site')
            ->and($manifest['environment']['branch'])->toBe('main')
            ->and($manifest['database']['driver'])->toBe('mariadb')
            ->and($manifest['local_runner']['name'])->toBe('ddev')
            ->and($manifest['local_runner']['provider'])->toBe('.ddev/providers/lifna.yaml')
            ->and($provider)
            ->toContain('db_pull_command')
            ->toContain('db_push_command')
            ->toContain('files_pull_command')
            ->toContain('files_push_command')
            ->and($ddevCommand)
            ->toContain('Usage: lifna [connect|status|spinup|pause|open|auth|login]')
            ->toContain('ddev lifna connect --site=<site> --environment=<environment> [--base-url=https://app.lifna.io] [--dev]')
            ->toContain('--base-url should be the Lifna app URL')
            ->and($client)
            ->toContain('/api/ddev/v1/sites/${lifna_site}/environments/${lifna_environment}')
            ->toContain('database_chunk_size="${LIFNA_DATABASE_CHUNK_SIZE:-768k}"')
            ->toContain('files_chunk_size="${LIFNA_FILES_CHUNK_SIZE:-${database_chunk_size}}"')
            ->toContain('upload_retry_count="${LIFNA_UPLOAD_RETRIES:-5}"')
            ->toContain('--retry-all-errors')
            ->toContain('upload_lifna -X POST')
            ->toContain('/push/files/chunk')
            ->toContain('/push/files/complete')
            ->toContain('local trusted_url="https://app.lifna.io"')
            ->toContain('pull-db')
            ->toContain('push-files')
            ->and($claude)
            ->toContain('Lifna is the source of truth')
            ->toContain('ddev pull lifna')
            ->toContain('ddev lifna spinup')
            ->toContain('ddev drush')
            ->toContain('git@github.com:agency/dream-site.git')
            ->and($agents)->toBe($claude)
            ->and($setup)
            ->toContain("DB_DRIVER='mariadb'")
            ->toContain("DB_FILE='database.sql.gz'")
            ->toContain('ddev import-db')
            ->and($readme)
            ->toContain('local dev kit')
            ->toContain('ddev pull lifna')
            ->toContain('ddev lifna pause')
            ->and(File::exists($extractPath . '/lifna-export/database.sql.gz'))->toBeTrue()
            ->and(File::exists($extractPath . '/lifna-export/files.tar.gz'))->toBeTrue()
            ->and(File::exists($extractPath . '/lifna-export/code.tar.gz'))->toBeTrue();

        $fakeBin = $extractPath . '/fake-bin';
        $ddevLog = $extractPath . '/ddev.log';
        File::makeDirectory($fakeBin, 0755, true);
        file_put_contents($fakeBin . '/ddev', "#!/usr/bin/env bash\nprintf '%s\\n' \"\$*\" >> \"\$DDEV_LOG\"\n");
        chmod($fakeBin . '/ddev', 0755);

        $connect = new Process([
            $ddevCommandPath,
            'connect',
            '--site=dream-site',
            '--environment=main',
        ], $extractPath, [
            'PATH' => $fakeBin . ':' . getenv('PATH'),
            'DDEV_LOG' => $ddevLog,
        ]);
        $connect->setInput("lft_visible_once\n");
        $connect->mustRun();

        expect($connect->getOutput())
            ->toContain('Connected this DDEV project to Lifna dream-site/main')
            ->and(file_get_contents($ddevLog))
            ->toContain('config --web-environment-add=LIFNA_BASE_URL=https://app.lifna.io')
            ->toContain('config --web-environment-add=LIFNA_SITE=dream-site')
            ->toContain('config --web-environment-add=LIFNA_ENVIRONMENT=main')
            ->toContain('config --web-environment-add=LIFNA_TOKEN=lft_visible_once')
            ->toContain('restart');

        $wrongBaseUrl = new Process([
            $ddevCommandPath,
            'connect',
            '--site=dream-site',
            '--environment=main',
            '--base-url=https://dream-site.lifna.site',
        ], $extractPath, [
            'PATH' => $fakeBin . ':' . getenv('PATH'),
            'DDEV_LOG' => $ddevLog,
        ]);
        $wrongBaseUrl->run();

        expect($wrongBaseUrl->getExitCode())
            ->toBe(64)
            ->and($wrongBaseUrl->getErrorOutput())
            ->toContain('--base-url should be the Lifna app URL');
    } finally {
        File::deleteDirectory($extractPath);
        File::deleteDirectory($exportsPath);
    }
});

test('site owner can request a local dev kit from the export form', function (): void {
    Queue::fake();
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);

    $user = User::factory()->create();
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'slug' => 'demo',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'status' => 'active',
    ]);

    try {
        $this->actingAs($user)
            ->get(route('exports.create', $site->slug))
            ->assertOk()
            ->assertSee('Lifna local dev kit');

        $this->actingAs($user)
            ->post(route('exports.store', $site->slug), [
                'environment_id' => $env->id,
                'type' => 'local_dev_kit',
                'gdpr_acknowledged' => '1',
            ])
            ->assertRedirect();

        $export = DataExportRequest::where('site_id', $site->id)->first();

        expect($export)->not->toBeNull()
            ->and($export->type)->toBe('local_dev_kit')
            ->and($export->status)->toBe('pending');
        Queue::assertPushed(App\Jobs\PrepareDataExportJob::class, fn ($job): bool => $job->exportId === $export->id);
        $this->actingAs($user)->getJson(route('exports.show', $export))
            ->assertOk()
            ->assertJson(['status' => 'pending', 'download_url' => null]);
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('export page can preselect an environment from environment page links', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'slug' => 'demo',
    ]);
    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Production',
        'slug' => 'main',
        'branch' => 'main',
        'status' => 'active',
    ]);
    $develop = Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Development',
        'slug' => 'develop',
        'branch' => 'develop',
        'status' => 'active',
    ]);

    $response = $this->actingAs($user)
        ->get(route('exports.create', [$site->slug, 'environment' => $develop->slug]))
        ->assertOk()
        ->assertSee('DDEV access token')
        ->assertSee('Prepare export');

    expect(substr_count((string) $response->getContent(), 'value="' . $develop->id . '" selected'))->toBe(2);
});

test('export requests describe their size, type and status for display', function (): void {
    $export = new DataExportRequest(['type' => 'site_files', 'status' => 'ready', 'file_size' => 41_343_078]);

    expect($export->formattedFileSize())->toBe('39.4 MB')
        ->and($export->typeLabel())->toBe('Public files')
        ->and($export->displayStatus())->toBe('ready')
        ->and($export->statusTone())->toBe('success');

    $export->expires_at = now()->subMinute();
    expect($export->displayStatus())->toBe('expired')
        ->and($export->statusTone())->toBe('neutral');

    $processing = new DataExportRequest(['type' => 'site_db', 'status' => 'processing', 'stage' => 'packaging']);
    expect($processing->displayStatus())->toBe('packaging')
        ->and($processing->statusTone())->toBe('info')
        ->and($processing->formattedFileSize())->toBeNull();
});

test('export history shows readable sizes and hides view links for expired exports', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'demo']);
    $environment = Environment::factory()->for($site)->create(['status' => 'active']);
    $expired = DataExportRequest::create([
        'user_id' => $user->id,
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'type' => 'site_files',
        'status' => 'ready',
        'file_size' => 41_343_078,
        'expires_at' => now()->subDay(),
    ]);
    $pending = DataExportRequest::create([
        'user_id' => $user->id,
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'type' => 'site_db',
        'status' => 'pending',
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($user)->get(route('exports.create', $site->slug))
        ->assertOk()
        ->assertSee('39.4 MB')
        ->assertDontSee('40,374.1 KB')
        ->assertSee('Expired')
        ->assertSee('href="' . route('exports.show', $pending) . '"', false)
        ->assertDontSee('href="' . route('exports.show', $expired) . '"', false)
        ->assertSee('data-export-type="local_dev_kit"', false)
        ->assertSee('data-gdpr-notice', false);
});

test('a failed export records why, and the export page and status check show it', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create(['status' => 'active']);
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('streamExportComponent')->once()->andReturn(['success' => false, 'output' => 'mysqldump: Got error 2013: Lost connection']);

    try {
        $service = new DataExportService($provisioner);
        $export = $service->createExport($user, $site, $environment, 'site_db');
        $service->runExport($export);
        $export->refresh();

        expect($export->status)->toBe('failed')
            ->and($export->failure_reason)->toBe('Could not export the database: mysqldump: Got error 2013: Lost connection');

        $this->actingAs($user)->get(route('exports.show', $export))
            ->assertOk()
            ->assertSee('Export failed')
            ->assertSee('Lost connection')
            ->assertSee('lucide:circle-x', false)
            ->assertDontSee('Return to export history for details.');
        $this->actingAs($user)->getJson(route('exports.show', $export))
            ->assertJson(['status' => 'failed', 'failure_reason' => 'Could not export the database: mysqldump: Got error 2013: Lost connection']);
        $this->actingAs($user)->get(route('exports.create', $site->slug))
            ->assertSee('data-export-failure', false)
            ->assertSee('Lost connection');
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('a failed export hides error details Lifna did not write', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create(['status' => 'active']);
    $exportsPath = storage_path('framework/testing/exports-' . Str::random(8));
    config()->set('lifna.exports_path', $exportsPath);
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('streamExportComponent')->once()->andThrow(new PDOException('SQLSTATE[HY000] secret-db-host.internal'));

    try {
        $service = new DataExportService($provisioner);
        $export = $service->createExport($user, $site, $environment, 'site_db');
        $service->runExport($export);

        expect($export->fresh()->failure_reason)->toBe('Lifna hit an unexpected error while preparing the export.');
    } finally {
        File::deleteDirectory($exportsPath);
    }
});

test('an old failed export without a reason still explains itself', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $environment = Environment::factory()->for($site)->create(['status' => 'active']);
    $export = DataExportRequest::create([
        'user_id' => $user->id,
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'type' => 'site_db',
        'status' => 'failed',
    ]);

    $this->actingAs($user)->get(route('exports.show', $export))
        ->assertOk()
        ->assertSee('No reason was recorded for this export.');
});
