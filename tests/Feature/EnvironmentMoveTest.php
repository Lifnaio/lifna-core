<?php

declare(strict_types=1);

use App\Jobs\MoveEnvironmentJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupArchiveCryptor;
use App\Services\BackupTransferUrls;
use App\Services\EnvironmentMoveService;
use App\Services\Infrastructure\PodDns;
use App\Services\MockSiteProvisioningService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\SyncService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Spatie\Permission\Models\Role;

const MOVE_COMMIT = '1111111111111111111111111111111111111111';

const MOVE_CAPABILITIES = ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1', 'environment.exec@1', 'environment.drush@1', 'environment.backup@1', 'environment.restore@1'];

/** Seals an archive the way the Pod agent does, so the backup taken before a move verifies. */
function moveTestSeal(string $plain, int $backupId): string
{
    $key = app(BackupArchiveCryptor::class)->podArchiveKey($backupId);
    [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);

    return "LIFNA-BK2\0" . pack('P', $backupId) . $header
        . sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
}

function moveTestFilesTarball(): string
{
    $dir = sys_get_temp_dir() . '/lifna-move-files-' . bin2hex(random_bytes(4));
    mkdir($dir . '/files', 0755, true);
    file_put_contents($dir . '/files/logo.png', 'png');
    exec('tar -czf ' . escapeshellarg($dir . '.tar.gz') . ' -C ' . escapeshellarg($dir) . ' files');

    return (string) file_get_contents($dir . '.tar.gz');
}

beforeEach(function (): void {
    Storage::fake('s3');
    Sleep::fake();
    $this->certificateErrors = 0;
    $this->connectionError = 'cURL error 60: SSL certificate problem: self-signed certificate';
    Http::fake(['*' => function (): mixed {
        if ($this->certificateErrors-- > 0) {
            throw new ConnectionException($this->connectionError);
        }

        return Http::response('ok');
    }]);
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
            return ['url' => "https://storage.test/{$path}?X-Amz-Signature=put", 'headers' => []];
        }

        public function download(string $disk, string $path): array
        {
            return ['url' => "https://storage.test/{$path}?X-Amz-Signature=get", 'headers' => []];
        }
    });

    // Plays both Pods: answers each operation and records which server ran it.
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        /** @var list<array{server: string, operation: string, params: array<string, mixed>}> */
        public array $calls = [];

        /** @var array<string, string> "server operation" => error */
        public array $failures = [];

        /** @var array<string, string> server slug => commit its checkout is on */
        public array $heads = [];

        public string $gitStatus = '';

        /** @var array<string, Closure(): void> operation => what happens elsewhere while the Pod runs it */
        public array $meanwhile = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            // The real dispatcher's placement rule, which the old copy's removal has to satisfy too.
            if ($environment instanceof Environment && $environment->server_id !== $server->id) {
                throw new InvalidArgumentException("Environment {$environment->id} is not hosted on {$server->slug}.");
            }
            $this->calls[] = ['server' => $server->slug, 'operation' => $operation, 'params' => $params];
            $job = new PodJob(['job_id' => 'test', 'operation' => $operation]);
            if (isset($this->meanwhile[$operation])) {
                ($this->meanwhile[$operation])();
            }
            if (isset($this->failures["{$server->slug} {$operation}"])) {
                return ['success' => false, 'result' => [], 'error' => $this->failures["{$server->slug} {$operation}"], 'job' => $job];
            }
            $result = match ($operation) {
                'environment.backup' => $this->backup($params),
                'environment.exec' => $this->exec($server, $params['argv']),
                'environment.drush' => ['exit_code' => 0, 'output' => str_starts_with((string) $params['command'], 'status') ? 'Successful' : ''],
                'environment.health' => ['exists' => true, 'http_status' => 200],
                'environment.ensure' => ['docroot' => '/var/www/html/web', 'healthy' => true],
                default => [],
            };

            return ['success' => true, 'result' => $result, 'error' => null, 'job' => $job];
        }

        /** @return list<string> */
        public function on(string $server): array
        {
            return array_values(array_map(fn (array $c): string => $c['operation'], array_filter($this->calls, fn (array $c): bool => $c['server'] === $server)));
        }

        /** @return list<string> */
        public function drushOn(string $server): array
        {
            return array_values(array_map(fn (array $c): string => (string) $c['params']['command'], array_filter($this->calls, fn (array $c): bool => $c['server'] === $server && $c['operation'] === 'environment.drush')));
        }

        /** @return list<list<string>> */
        public function execsOn(string $server): array
        {
            return array_values(array_map(fn (array $c): array => $c['params']['argv'], array_filter($this->calls, fn (array $c): bool => $c['server'] === $server && $c['operation'] === 'environment.exec')));
        }

        /** @param list<string> $argv */
        private function exec(Server $server, array $argv): array
        {
            $stdout = match (true) {
                $argv === ['git', 'rev-parse', 'HEAD'] => ($this->heads[$server->slug] ?? MOVE_COMMIT) . "\n",
                ($argv[1] ?? null) === 'status' => $this->gitStatus,
                default => '',
            };

            return ['exit_code' => 0, 'stdout' => $stdout, 'stderr' => ''];
        }

        /** @param array<string, mixed> $params */
        private function backup(array $params): array
        {
            $payloads = ['db' => gzencode('-- MariaDB dump'), 'files' => moveTestFilesTarball()];
            $result = [];
            foreach ($params['uploads'] as $kind => $upload) {
                $sealed = moveTestSeal($payloads[$kind], $params['key_id']);
                Storage::disk('s3')->put(ltrim((string) parse_url((string) $upload['url'], PHP_URL_PATH), '/'), $sealed);
                $result[$kind] = ['bytes' => strlen($sealed), 'sha256' => hash('sha256', $sealed)];
            }

            return $result;
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);

    $this->dns = new class extends PodDns
    {
        /** @var list<array{0: string, 1: string, 2: string}> */
        public array $calls = [];

        public function point(string $host, Server $server): bool
        {
            $this->calls[] = ['point', $host, $server->slug];

            return true;
        }

        public function remove(string $host, Server $server): void
        {
            $this->calls[] = ['remove', $host, $server->slug];
        }
    };
    app()->instance(PodDns::class, $this->dns);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));

    $this->source = Server::factory()->create(['slug' => 'pod-a', 'name' => 'production-1', 'pool' => 'production', 'public_ipv4' => '203.0.113.1', 'capabilities' => MOVE_CAPABILITIES]);
    $this->target = Server::factory()->create(['slug' => 'pod-b', 'name' => 'production-2', 'pool' => 'production', 'public_ipv4' => '203.0.113.2', 'capabilities' => MOVE_CAPABILITIES]);
    $this->site = Site::factory()->create(['slug' => 'acme', 'type' => 'git', 'git_remote_url' => 'https://git.example.com/acme.git', 'db_driver' => 'mariadb']);
    $this->env = Environment::factory()->for($this->site)->create([
        'slug' => 'main', 'name' => 'Production', 'type' => 'production', 'server_id' => $this->source->id,
        'server_path' => "lifna-acme-main-{$this->site->id}-data", 'drupal_docroot' => '/var/www/html/web', 'url' => 'https://acme.lifna.test',
    ]);
});

test('an environment moves to another pod with its data and leaves the old copy behind for removal', function (): void {
    $moved = app(EnvironmentMoveService::class)->move($this->env, $this->target);

    expect($moved)->toBeTrue();
    $env = $this->env->fresh();
    expect($env->server_id)->toBe($this->target->id)
        ->and($env->server_path)->toBe("lifna-acme-main-{$this->site->id}-data")
        ->and($env->status)->toBe('active')
        ->and($env->health_message)->toContain('Moved from production-1 to production-2');

    $backup = Backup::sole();
    expect($backup->environment_id)->toBe($env->id)
        ->and($backup->status)->toBe('complete')
        ->and($backup->type)->toBe('pre_sync')
        ->and($backup->notes)->toContain('before moving');

    expect($this->runner->on('pod-a'))->toContain('environment.backup')->toContain('resources.remove')
        ->not->toContain('environment.ensure')->not->toContain('environment.restore');
    expect($this->runner->on('pod-b'))->toContain('database.ensure')->toContain('git.fetch')->toContain('environment.ensure')->toContain('environment.restore')
        ->not->toContain('environment.backup')->not->toContain('resources.remove');
    $restore = collect($this->runner->calls)->firstWhere('operation', 'environment.restore');
    expect($restore['params']['key_id'])->toBe($backup->id)
        ->and($restore['params']['downloads']['db']['sha256'])->toBe($backup->archive_checksums['db']);

    // Maintenance goes on where the data is copied from and off once it has landed.
    expect($this->runner->drushOn('pod-a'))->toContain('state:set system.maintenance_mode 1 --input-format=integer')
        ->and($this->runner->drushOn('pod-b'))->toContain('state:set system.maintenance_mode 0 --input-format=integer')->toContain('cache:rebuild');

    $host = parse_url((string) $env->url, PHP_URL_HOST);
    expect($this->dns->calls)->toContain(['point', $host, 'pod-b'])->not->toContain(['point', $host, 'pod-a']);

    $removals = collect($this->runner->calls)->where('server', 'pod-a')->where('operation', 'resources.remove')->pluck('params')->values();
    expect($removals[0]['containers'])->toContain('lifna-acme-main')
        ->and($removals[0]['volumes'])->toContain("lifna-acme-main-{$this->site->id}-data")
        ->and($removals[1]['containers'])->toBe(['lifna-acme-redis', 'lifna-acme-db']);

    $action = Action::where('type', 'move')->sole();
    expect($action->status)->toBe('success')
        ->and($action->type_label)->toBe('Move to another server')
        ->and($action->environment_id)->toBe($env->id);
});

test('the new copy is checked out at the commit the old one ran and rebuilt', function (): void {
    $this->runner->heads['pod-b'] = str_repeat('2', 40);

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    $execs = $this->runner->execsOn('pod-b');
    expect($execs)->toContain(['git', 'reset', '--hard', MOVE_COMMIT])
        ->and(collect($execs)->contains(fn (array $argv): bool => str_contains(implode(' ', $argv), 'composer install')))->toBeTrue();
});

test('the site sidecars stay on the old pod while another of its environments runs there', function (): void {
    Environment::factory()->for($this->site)->create(['slug' => 'develop', 'type' => 'development', 'server_id' => $this->source->id]);

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    $removals = collect($this->runner->calls)->where('server', 'pod-a')->where('operation', 'resources.remove');
    expect($removals)->toHaveCount(1)
        ->and($removals->first()['params']['containers'])->not->toContain('lifna-acme-db');
});

test('a failed restore puts the environment back on its old pod and removes the new copy', function (): void {
    $this->runner->failures['pod-b environment.restore'] = 'checksum mismatch';

    $moved = app(EnvironmentMoveService::class)->move($this->env, $this->target);

    expect($moved)->toBeFalse();
    $env = $this->env->fresh();
    expect($env->server_id)->toBe($this->source->id)
        ->and($env->server_path)->toBe("lifna-acme-main-{$this->site->id}-data")
        ->and($env->drupal_docroot)->toBe('/var/www/html/web')
        ->and($env->status)->toBe('active')
        ->and($env->health_message)->toContain('checksum mismatch');

    $host = parse_url((string) $env->url, PHP_URL_HOST);
    $points = array_values(array_filter($this->dns->calls, fn (array $c): bool => $c[0] === 'point'));
    expect(end($points))->toBe(['point', $host, 'pod-a']);

    expect($this->runner->on('pod-a'))->not->toContain('resources.remove');
    $removals = collect($this->runner->calls)->where('server', 'pod-b')->where('operation', 'resources.remove')->pluck('params')->values();
    expect($removals)->toHaveCount(2)
        ->and($removals[0]['containers'])->toContain('lifna-acme-main')
        ->and($removals[1]['containers'])->toBe(['lifna-acme-redis', 'lifna-acme-db']);
    expect($this->runner->drushOn('pod-a'))->toContain('state:set system.maintenance_mode 0 --input-format=integer');

    $action = Action::where('type', 'move')->sole();
    expect($action->status)->toBe('failed')->and($action->message)->toContain('back on production-1');
});

test('a move restarts the new copy when its certificate was not issued, so the router asks again', function (): void {
    config(['lifna.pod.domain' => 'pods.example']);
    $this->certificateErrors = 1;

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    expect($this->runner->on('pod-b'))->toContain('environment.stop')->toContain('environment.start')
        ->and($this->runner->on('pod-a'))->not->toContain('environment.stop')
        ->and($this->env->fresh()->server_id)->toBe($this->target->id);
    Http::assertSent(fn ($request): bool => $request->url() === rtrim((string) $this->env->fresh()->url, '/') . '/');
});

test('a move does not restart a copy whose certificate is valid or cannot be checked from here', function (): void {
    config(['lifna.pod.domain' => 'pods.example']);
    $this->certificateErrors = 10;
    $this->connectionError = 'cURL error 28: Connection timed out';

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    expect($this->runner->on('pod-b'))->not->toContain('environment.stop');
});

test('a move goes back to the old pod when the new one never gets a certificate', function (): void {
    config(['lifna.pod.domain' => 'pods.example']);
    $this->certificateErrors = 10;

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeFalse();

    expect($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and(collect($this->dns->calls)->last(fn (array $c): bool => $c[0] === 'point')[2])->toBe('pod-a')
        ->and(Action::where('type', 'move')->sole()->status)->toBe('failed');
});

test('the backup is checked after visitors are back, not while the site waits in maintenance mode', function (): void {
    $this->runner->meanwhile['environment.restore'] = function (): void {
        $this->verifiedBeforeRestore = Backup::sole()->verified_at !== null;
    };

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    expect($this->verifiedBeforeRestore)->toBeFalse()
        ->and(Backup::sole()->verified_at)->not->toBeNull()
        ->and($this->runner->on('pod-a'))->toContain('resources.remove');
});

test('the old copy is kept when the backup the move was made from cannot be read back', function (): void {
    $this->runner->meanwhile['environment.restore'] = function (): void {
        foreach (Backup::sole()->offsite_paths as $path) {
            Storage::disk('s3')->put($path, 'not an archive');
        }
    };

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    $action = Action::where('type', 'move')->sole();
    expect($action->status)->toBe('success')
        ->and($action->message)->toContain('did not pass its check')->toContain('old copy on production-1 was kept')
        ->and($this->env->fresh()->server_id)->toBe($this->target->id)
        ->and($this->runner->on('pod-a'))->not->toContain('resources.remove');
});

test('a move whose worker died before the switch is recovered within minutes', function (): void {
    $action = Action::create([
        'site_id' => $this->site->id, 'environment_id' => $this->env->id, 'type' => 'move', 'status' => 'running', 'started_at' => now()->subMinutes(5),
        'heartbeat_at' => now()->subMinutes(3),
        'metadata' => ['phase' => 'preparing', 'source_server_id' => $this->source->id, 'target_server_id' => $this->target->id, 'maintenance' => true],
    ]);
    $this->env->update(['status' => 'syncing']);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toContain('before anything changed')->toContain('worker running it stopped')
        ->and($this->env->fresh()->status)->toBe('active')
        ->and($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and($this->runner->drushOn('pod-a'))->toContain('state:set system.maintenance_mode 0 --input-format=integer');
});

test('a move that is alive, or between waits on a Pod, is left running', function (?int $secondsAgo): void {
    $action = Action::create([
        'site_id' => $this->site->id, 'environment_id' => $this->env->id, 'type' => 'move', 'status' => 'running', 'started_at' => now()->subMinutes(20),
        'heartbeat_at' => $secondsAgo === null ? null : now()->subSeconds($secondsAgo),
        'metadata' => ['phase' => 'preparing', 'source_server_id' => $this->source->id, 'target_server_id' => $this->target->id, 'maintenance' => true],
    ]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('running')
        ->and($this->runner->calls)->toBe([]);
})->with(['beat 30 seconds ago' => [30], 'no heartbeat' => [null]]);

test('an attempt that was closed during its backup stops without switching or undoing anything', function (): void {
    $this->runner->meanwhile['environment.backup'] = fn () => Action::where('type', 'move')->sole()->fail('Closed by recovery.');

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeFalse();

    $action = Action::where('type', 'move')->sole();
    expect($action->status)->toBe('failed')
        ->and($action->message)->toBe('Closed by recovery.')
        ->and($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and($this->runner->on('pod-b'))->toBe([])
        ->and($this->runner->drushOn('pod-a'))->not->toContain('state:set system.maintenance_mode 0 --input-format=integer');
});

test('an attempt that was closed during its restore does not remove the old copy', function (): void {
    $this->runner->meanwhile['environment.restore'] = fn () => Action::where('type', 'move')->sole()->fail('Closed by recovery.');

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeFalse();

    expect(Action::where('type', 'move')->sole()->status)->toBe('failed')
        ->and($this->runner->on('pod-a'))->not->toContain('resources.remove')
        ->and($this->runner->on('pod-b'))->not->toContain('resources.remove');
});

test('a failed create on the new pod rolls back without touching the old copy', function (): void {
    $this->runner->failures['pod-b environment.ensure'] = 'image pull failed';

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeFalse();

    expect($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and($this->env->fresh()->status)->toBe('active')
        ->and($this->runner->on('pod-a'))->not->toContain('resources.remove');
});

test('a checkout with uncommitted changes is refused before anything changes', function (): void {
    $this->runner->gitStatus = " M composer.json\n M web/sites/default/settings.php\n";

    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeFalse();

    expect($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and($this->env->fresh()->status)->toBe('active')
        ->and(Backup::count())->toBe(0)
        ->and($this->runner->on('pod-b'))->toBe([])
        ->and(Action::where('type', 'move')->sole()->message)->toContain('composer.json')->not->toContain('settings.php');
});

test('scaffold example files that composer rewrites do not block a move, but a real change beside them does', function (): void {
    $this->runner->gitStatus = " M public_html/sites/example.settings.local.php\n M web/sites/development.services.yml\n";
    expect(app(EnvironmentMoveService::class)->move($this->env, $this->target))->toBeTrue();

    $this->runner->gitStatus = " M public_html/sites/example.settings.local.php\n M public_html/sites/sites.php\n";
    $this->env->refresh()->update(['status' => 'active']);
    expect(app(EnvironmentMoveService::class)->move($this->env->fresh(), $this->source))->toBeFalse()
        ->and(Action::where('type', 'move')->latest('id')->first()?->message)->toContain('sites/sites.php')->not->toContain('example.settings');
});

test('a move that dies after the switch is rolled back by the job', function (): void {
    $action = Action::create([
        'site_id' => $this->site->id, 'environment_id' => $this->env->id, 'type' => 'move', 'status' => 'running',
        'metadata' => ['phase' => 'switched', 'source_server_id' => $this->source->id, 'target_server_id' => $this->target->id,
            'original' => ['server_path' => $this->env->server_path, 'url' => $this->env->url, 'drupal_docroot' => '/var/www/html/web'], 'maintenance' => false],
    ]);
    $this->env->update(['server_id' => $this->target->id, 'server_path' => null, 'status' => 'syncing']);

    (new MoveEnvironmentJob($this->env, $this->target, $action->id))->failed(new RuntimeException('worker timed out'));

    expect($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and($this->env->fresh()->server_path)->toBe("lifna-acme-main-{$this->site->id}-data")
        ->and($action->fresh()->status)->toBe('failed');
});

test('moves are refused when they cannot be done safely', function (string $case, string $message): void {
    match ($case) {
        'same pod' => $this->target = $this->source,
        'site without git' => $this->site->update(['git_remote_url' => null, 'type' => 'new']),
        'environment on core' => $this->env->update(['server_id' => null]),
        'role made for previews' => $this->target->update(['pool' => 'preview']),
        'agent without restores' => $this->target->update(['capabilities' => array_values(array_diff(MOVE_CAPABILITIES, ['environment.restore@1']))]),
        'pod not active' => $this->target->update(['status' => 'offline']),
        'another customer\'s server' => $this->target->update(['user_id' => User::factory()->create()->id]),
        'backups not configured' => config(['lifna.backup_offsite.disk' => null]),
        'already moving' => Action::create(['site_id' => $this->site->id, 'environment_id' => $this->env->id, 'type' => 'move', 'status' => 'running']),
        'environment busy' => $this->env->update(['status' => 'deploying']),
    };

    expect(app(EnvironmentMoveService::class)->refusal($this->env->fresh(), $this->target->fresh()))->toContain($message);
})->with([
    ['same pod', 'already runs on'],
    ['site without git', 'git repository'],
    ['environment on core', 'running on a Pod'],
    ['role made for previews', 'not production'],
    ['agent without restores', 'agent update'],
    ['pod not active', "isn't ready"],
    ['another customer\'s server', "customer's own server"],
    ['backups not configured', 'LIFNA_BACKUP_OFFSITE_DISK'],
    ['already moving', 'already being moved'],
    ['environment busy', 'Wait until it is active'],
]);

test('force lets an environment onto a pod made for another role', function (): void {
    $this->target->update(['pool' => 'preview']);

    expect(app(EnvironmentMoveService::class)->refusal($this->env, $this->target->fresh(), force: true))->toBeNull();
});

test('a dedicated site only moves between servers its owner has', function (): void {
    $this->site->update(['hosting' => 'dedicated']);

    expect(app(EnvironmentMoveService::class)->refusal($this->env->fresh(), $this->target))->toContain('another server they own');

    $this->target->update(['user_id' => $this->site->user_id]);
    expect(app(EnvironmentMoveService::class)->refusal($this->env->fresh(), $this->target->fresh()))->toBeNull();
});

test('a staging copy moves to its own server, takes data from the live one there and leaves the live site alone', function (): void {
    $owner = $this->site->user;
    Server::query()->update(['user_id' => $owner->id, 'pool' => 'shared']);
    $this->site->update(['hosting' => 'dedicated', 'server_id' => $this->source->id, 'staging_server_id' => $this->target->id]);
    $staging = Environment::factory()->for($this->site)->create([
        'slug' => 'develop', 'name' => 'Test', 'type' => 'development', 'status' => 'active', 'server_id' => $this->source->id,
        'server_path' => "lifna-acme-develop-{$this->site->id}-data", 'drupal_docroot' => '/var/www/html/web', 'url' => 'https://develop.acme.lifna.test',
    ]);

    expect(app(EnvironmentMoveService::class)->move($staging, $this->target->fresh()))->toBeTrue()
        ->and($staging->fresh()->server_id)->toBe($this->target->id)
        ->and($this->env->fresh()->server_id)->toBe($this->source->id);

    $this->runner->calls = [];
    app(SyncService::class)->runSync($this->env->fresh(), $staging->fresh(), $owner, 'data');

    expect($this->runner->on('pod-a'))->toContain('environment.backup')->not->toContain('environment.restore')
        ->and($this->runner->on('pod-b'))->toContain('environment.restore')
        ->and($staging->fresh()->health_message)->toBe('Copied the database and files from Production.');
});

test('a pooled site can move onto a server that became its owner\'s', function (): void {
    $this->target->update(['user_id' => $this->site->user_id]);

    expect(app(EnvironmentMoveService::class)->refusal($this->env->fresh(), $this->target->fresh()))->toBeNull();
});

test('the command moves an environment and reports refusals', function (): void {
    $this->artisan('lifna:env-move', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-b', '--force' => true])
        ->expectsOutputToContain('Moved Production from production-1 to production-2')
        ->assertSuccessful();
    expect($this->env->fresh()->server_id)->toBe($this->target->id);

    $this->artisan('lifna:env-move', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-b'])
        ->expectsOutputToContain('already runs on')
        ->assertFailed();
    $this->artisan('lifna:env-move', ['site' => 'acme', 'env' => 'nope', 'server' => 'pod-b'])->assertFailed();
});

test('the command asks before moving', function (): void {
    $this->artisan('lifna:env-move', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-b'])
        ->expectsConfirmation('Move acme/main from pod-a to pod-b? It goes into maintenance mode while its data is copied.', 'no')
        ->assertFailed();

    expect($this->env->fresh()->server_id)->toBe($this->source->id)
        ->and($this->runner->calls)->toBe([]);
});

test('admins see which pod each environment runs on and can move it from the admin page of the site', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    $this->actingAs($admin)->get(route('admin.sites.show', $this->site))
        ->assertOk()
        ->assertSee('data-pod-hosting', false)
        ->assertSee('production-1')
        ->assertSee(route('admin.servers') . '#server-pod-a', false)
        ->assertSee(route('admin.environments.move', $this->env), false)
        ->assertSee('production-2');
});

test('customers do not see pod placement or the move control', function (): void {
    $this->actingAs($this->site->user)->get(route('sites.show', 'acme'))
        ->assertOk()
        ->assertDontSee('data-pod-hosting', false)
        ->assertDontSee('production-1')
        ->assertDontSee(route('admin.environments.move', $this->env), false);
});

test('only admins can start a move, which is queued as an action', function (): void {
    Queue::fake();

    $this->actingAs($this->site->user)
        ->post(route('admin.environments.move', $this->env), ['server_id' => $this->target->id])
        ->assertForbidden();
    Queue::assertNothingPushed();

    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    $this->actingAs($admin)
        ->post(route('admin.environments.move', $this->env), ['server_id' => $this->target->id])
        ->assertRedirect()
        ->assertSessionHas('success');

    Queue::assertPushed(MoveEnvironmentJob::class, 1);
    expect(Action::where('type', 'move')->sole()->status)->toBe('pending');

    $this->actingAs($admin)
        ->post(route('admin.environments.move', $this->env), ['server_id' => $this->target->id])
        ->assertSessionHas('error', 'Production is already being moved.');
    Queue::assertPushed(MoveEnvironmentJob::class, 1);
});
