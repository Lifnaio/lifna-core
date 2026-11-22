<?php

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DataExportService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('local dev kit export bundles DDEV and agent setup files', function (): void {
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
        $export = app(DataExportService::class)->createExport($user, $site, $env, 'local_dev_kit');

        expect($export->status)->toBe('ready')
            ->and($export->type)->toBe('local_dev_kit')
            ->and($export->file_path)->toEndWith('.tar.gz');

        File::makeDirectory($extractPath, 0755, true);
        (new Process(['tar', '-xzf', $export->file_path, '-C', $extractPath]))->mustRun();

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
            ->and($export->status)->toBe('ready');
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
