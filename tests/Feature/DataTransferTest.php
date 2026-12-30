<?php

declare(strict_types=1);

use App\Jobs\RunDataTransferJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\DataTransfer;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupArchiveCryptor;
use App\Services\BackupTransferUrls;
use App\Services\DataTransferService;
use App\Services\LocalAccessTokenService;
use App\Services\MockSiteProvisioningService;
use App\Services\PodBackupService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('s3');
    config([
        'lifna.pod.enabled' => true,
        'lifna.backup.enabled' => true,
        'lifna.backup.encryption_key' => base64_encode(random_bytes(32)),
        'lifna.backup_offsite.disk' => 's3',
        'lifna.backup_offsite.prefix' => 'lifna-backups',
    ]);
    $this->storage = new class extends BackupTransferUrls
    {
        /** @var array<string, array<int, array{etag: string, bytes: int}>> parts that arrived, by path */
        public array $parts = [];

        /** @var list<string> */
        public array $abandoned = [];

        public function supports(string $disk): bool
        {
            return true;
        }

        public function upload(string $disk, string $path): array
        {
            return ['url' => "https://storage.test/{$path}?put"];
        }

        public function download(string $disk, string $path): array
        {
            return ['url' => "https://storage.test/{$path}?get"];
        }

        public function startParts(string $disk, string $path): string
        {
            $this->parts[$path] = [];

            return 'upload-' . basename($path);
        }

        public function uploadPart(string $disk, string $path, string $uploadId, int $number, int $ttlMinutes): array
        {
            return ['url' => "https://storage.test/{$path}?part={$number}"];
        }

        public function arrivedParts(string $disk, string $path, string $uploadId): array
        {
            ksort($this->parts[$path]);

            return $this->parts[$path];
        }

        public function finishParts(string $disk, string $path, string $uploadId, array $parts): void
        {
            Storage::disk($disk)->put($path, 'uploaded');
        }

        public function abandonParts(string $disk, string $path, string $uploadId): void
        {
            $this->abandoned[] = $path;
        }

        /** Plays the add-on: every part it was given a link for arrives. */
        public function receive(array $uploads, ?int $only = null): void
        {
            foreach ($uploads as $upload) {
                foreach ($upload['parts'] as $part) {
                    if ($only === null || $part['number'] === $only) {
                        $this->parts[ltrim((string) parse_url((string) $part['url'], PHP_URL_PATH), '/')][$part['number']] = ['etag' => 'e' . $part['number'], 'bytes' => $part['bytes']];
                    }
                }
            }
        }
    };
    app()->instance(BackupTransferUrls::class, $this->storage);

    $this->pod = new class(app(PodJobService::class)) extends PodJobRunner
    {
        /** @var list<string> */
        public array $calls = [];

        /** @var array<string, array<string, mixed>> */
        public array $params = [];

        /** @var array<string, array{0: string, 1: array<string, mixed>}> errors and results, by operation */
        public array $failures = [];

        public string $bootstrap = 'Successful';

        public int $httpStatus = 200;

        public bool $damagedBackup = false;

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = $operation;
            $this->params[$operation] = $params;
            $job = new PodJob(['job_id' => 'test', 'operation' => $operation]);
            if (isset($this->failures[$operation])) {
                return ['success' => false, 'result' => $this->failures[$operation][1], 'error' => $this->failures[$operation][0], 'job' => $job];
            }
            $result = match ($operation) {
                'environment.backup' => $this->store($params['uploads'], $params['key_id']),
                'environment.export' => $this->store($params['uploads']),
                'environment.drush' => ['exit_code' => 0, 'output' => $this->bootstrap],
                'environment.import' => ['changed' => true],
                'environment.health' => ['running' => true, 'http_status' => $this->httpStatus],
                default => [],
            };

            return ['success' => true, 'result' => $result, 'error' => null, 'job' => $job];
        }

        private function store(array $uploads, ?int $sealFor = null): array
        {
            $result = ['database_path' => null];
            foreach ($uploads as $kind => $upload) {
                $archive = $sealFor === null || $this->damagedBackup ? "archive of {$kind}" : $this->seal($kind, $sealFor);
                Storage::disk('s3')->put(ltrim((string) parse_url((string) $upload['url'], PHP_URL_PATH), '/'), $archive);
                $result[$kind] = ['bytes' => strlen($archive), 'sha256' => hash('sha256', $archive)];
            }

            return $result;
        }

        private function seal(string $kind, int $backupId): string
        {
            $plain = (string) gzencode($kind === 'db' ? "CREATE TABLE users (uid int);\n-- Dump completed\n" : (string) shell_exec('tar -cf - -C ' . escapeshellarg(resource_path('views/errors')) . ' .'));
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(app(BackupArchiveCryptor::class)->podArchiveKey($backupId));

            return "LIFNA-BK2\0" . pack('P', $backupId) . $header
                . sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        }
    };
    app()->instance(PodJobRunner::class, $this->pod);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));

    $this->user = User::factory()->create();
    $this->site = Site::factory()->create(['user_id' => $this->user->id, 'slug' => 'acme', 'db_driver' => 'mariadb']);
    $this->server = Server::factory()->create([
        'status' => 'active',
        'last_heartbeat_at' => now(),
        'capabilities' => [PodBackupService::BACKUP_CAPABILITY, PodBackupService::RESTORE_CAPABILITY, 'environment.drush@1', DataTransferService::EXPORT_CAPABILITY, DataTransferService::IMPORT_CAPABILITY],
    ]);
    $this->env = Environment::factory()->create([
        'site_id' => $this->site->id, 'server_id' => $this->server->id, 'slug' => 'staging', 'name' => 'staging', 'type' => 'staging', 'status' => 'active',
        'db_name' => 'drupal_staging', 'db_user' => 'drupal_staging', 'db_password' => 'secret',
    ]);
    $this->token = fn (array $abilities = ['pull', 'push'], $expires = null, ?User $user = null): string => app(LocalAccessTokenService::class)
        ->issue($user ?? $this->user, $this->site, $this->env, 'DDEV', $abilities, $expires ?? now()->addDay())[1];
    $this->url = fn (string $path = ''): string => "/api/ddev/v1/sites/acme/environments/{$this->env->slug}/transfers{$path}";
    $this->production = fn (array $state = []) => $this->env->update(['type' => 'production', 'slug' => 'main', 'name' => 'main', ...$state]);
    $this->push = (fn (array $body = []): Illuminate\Testing\TestResponse => $this->withToken(($this->token)())->postJson(($this->url)(), ['direction' => 'push', 'archives' => ['db' => ['bytes' => 100, 'sha256' => str_repeat('a', 64)]], ...$body]));
    $this->pushAll = function (array $body = []): DataTransfer {
        $started = ($this->push)($body)->assertCreated();
        $this->storage->receive($started->json('uploads'));
        $this->postJson(($this->url)('/' . $started->json('id') . '/complete'))->assertStatus(202);

        return DataTransfer::where('ulid', $started->json('id'))->firstOrFail();
    };
});

test('a push backs the environment up, imports the upload and checks Drupal', function (): void {
    $transfer = ($this->pushAll)(['archives' => ['db' => ['bytes' => 100, 'sha256' => str_repeat('a', 64)], 'files' => ['bytes' => 200, 'sha256' => str_repeat('b', 64)]]]);

    expect($transfer->status)->toBe('complete')
        ->and($this->pod->calls)->toBe(['environment.backup', 'environment.import', 'environment.drush', 'environment.drush', 'environment.drush', 'environment.health', 'environment.drush'])
        ->and($this->pod->params['environment.import']['downloads']['files'])->toMatchArray(['bytes' => 200, 'sha256' => str_repeat('b', 64)])
        ->and($transfer->backup->status)->toBe('complete')
        ->and($transfer->archives_deleted_at)->not->toBeNull()
        ->and($this->env->fresh()->status)->toBe('active')
        ->and($transfer->action->status)->toBe('success')
        ->and($transfer->action->type)->toBe('data_push');
    Storage::disk('s3')->assertMissing($transfer->archives['db']['path']);
});

test('an interrupted upload carries on with only the parts that are missing', function (): void {
    $bytes = DataTransferService::PART_BYTES * 2 + 5;
    $started = ($this->push)(['archives' => ['db' => ['bytes' => $bytes, 'sha256' => str_repeat('a', 64)]]])->assertCreated();
    expect(array_column($started->json('uploads.db.parts'), 'bytes'))->toBe([DataTransferService::PART_BYTES, DataTransferService::PART_BYTES, 5]);
    $this->storage->receive($started->json('uploads'), only: 2);
    $path = ($this->url)('/' . $started->json('id'));

    $this->postJson("{$path}/complete")->assertStatus(422);
    $again = $this->getJson($path)->assertOk()->assertJsonPath('status', 'uploading');
    expect(array_column($again->json('uploads.db.parts'), 'number'))->toBe([1, 3])
        ->and($this->pod->calls)->toBe([]);

    $this->storage->receive($again->json('uploads'));
    $this->postJson("{$path}/complete")->assertStatus(202)->assertJsonPath('status', 'complete');
});

test('production refuses a push until its owner allows one, and then only when it is named', function (): void {
    ($this->production)();
    ($this->push)(['confirm' => 'acme/main'])->assertForbidden();

    $this->env->update(['data_uploads_allowed_until' => now()->addHour()]);
    ($this->push)()->assertStatus(422);
    ($this->push)(['confirm' => 'acme/staging'])->assertStatus(422);
    ($this->push)(['confirm' => 'acme/main'])->assertCreated();
    expect($this->pod->calls)->toBe([]);
});

test('a server that can not back up refuses a push before anything is sent', function (string $missing): void {
    ($this->production)(['data_uploads_allowed_until' => now()->addHour()]);
    $this->server->update(['capabilities' => array_values(array_diff($this->server->capabilities, [$missing]))]);

    ($this->push)(['confirm' => 'acme/main'])->assertStatus(409)->assertJsonPath('message', "Lifna can't back up Production at the moment, so its data can't be replaced. Its Backups page says why.");

    expect($this->pod->calls)->toBe([])->and(DataTransfer::count())->toBe(0);
})->with([PodBackupService::BACKUP_CAPABILITY, PodBackupService::RESTORE_CAPABILITY]);

test('an upload that outlives the hour production was open for is not imported', function (): void {
    ($this->production)(['data_uploads_allowed_until' => now()->addHour()]);
    $started = ($this->push)(['confirm' => 'acme/main'])->assertCreated();
    $this->storage->receive($started->json('uploads'));

    $this->travel(61)->minutes();
    $this->server->update(['last_heartbeat_at' => now()]);
    $this->postJson(($this->url)('/' . $started->json('id') . '/complete'))->assertForbidden();
    expect($this->pod->calls)->toBe([]);
});

test('a push needs a working token that may push', function (): void {
    $body = ['direction' => 'push', 'archives' => ['db' => ['bytes' => 1, 'sha256' => str_repeat('a', 64)]]];
    $this->postJson(($this->url)(), $body)->assertUnauthorized();
    $this->withToken(($this->token)(['pull']))->postJson(($this->url)(), $body)->assertUnauthorized();
    $this->withToken(($this->token)(['push'], now()->subMinute()))->postJson(($this->url)(), $body)->assertUnauthorized();
    $this->withToken(($this->token)(['push'], null, User::factory()->create()))->postJson(($this->url)(), $body)->assertForbidden();
    expect(DataTransfer::count())->toBe(0);
});

test('a transfer can only be seen by the person who started it, on its own environment', function (): void {
    $id = ($this->push)()->json('id');
    $other = Environment::factory()->create(['site_id' => $this->site->id, 'slug' => 'other', 'status' => 'active']);
    $account = app(LocalAccessTokenService::class)->issue($this->user, null, null, 'Account', ['pull', 'push'], now()->addDay())[1];

    $this->withToken($account)->getJson("/api/ddev/v1/sites/acme/environments/{$other->slug}/transfers/{$id}")->assertNotFound();
    $this->withToken($account)->getJson(($this->url)('/01hzzzzzzzzzzzzzzzzzzzzzzz'))->assertNotFound();
    $admin = User::factory()->create();
    DataTransfer::query()->update(['user_id' => $admin->id]);
    $this->withToken($account)->getJson(($this->url)("/{$id}"))->assertNotFound();
});

test('nothing is imported when the backup fails', function (): void {
    $this->pod->failures['environment.backup'] = ['disk full', []];
    $transfer = ($this->pushAll)();

    expect($transfer->status)->toBe('failed')
        ->and($transfer->error)->toContain('nothing was changed')->toContain('disk full')
        ->and($this->pod->calls)->not->toContain('environment.import')
        ->and($this->env->fresh()->status)->toBe('active');
});

test('nothing is imported when the backup can not be read back', function (): void {
    $this->pod->damagedBackup = true;
    $transfer = ($this->pushAll)();

    expect($transfer->status)->toBe('failed')
        ->and($transfer->error)->toContain('nothing was changed')
        ->and($this->pod->calls)->toBe(['environment.backup'])
        ->and($this->env->fresh()->status)->toBe('active');
});

test('a first import takes its own checked backup when there is no earlier one', function (): void {
    ($this->production)(['data_uploads_allowed_until' => now()->addHour(), 'drupal_installed_at' => null]);
    expect(Backup::count())->toBe(0);
    $transfer = ($this->pushAll)(['confirm' => 'acme/main']);

    expect($transfer->status)->toBe('complete')
        ->and($transfer->backup->verified_at)->not->toBeNull()
        ->and($transfer->backup->created_at->lte($transfer->action->finished_at))->toBeTrue()
        ->and(array_slice($this->pod->calls, 0, 2))->toBe(['environment.backup', 'environment.import']);
});

test('a database and files sent together are undone together', function (): void {
    $this->pod->failures['environment.import'] = ['files disk full', ['changed' => true]];
    $transfer = ($this->pushAll)(['archives' => ['db' => ['bytes' => 100, 'sha256' => str_repeat('a', 64)], 'files' => ['bytes' => 200, 'sha256' => str_repeat('b', 64)]]]);

    expect(array_keys($this->pod->params['environment.restore']['downloads']))->toBe(['db', 'files'])
        ->and($transfer->error)->toContain('put back to how it was')->not->toContain('--skip-db');
});

test('files that fail after their database say the two no longer match, and how to undo both', function (): void {
    $files = ['archives' => ['files' => ['bytes' => 200, 'sha256' => str_repeat('b', 64)]]];
    $database = ($this->pushAll)();
    $this->pod->failures['environment.import'] = ['the archive is damaged', ['changed' => false]];

    $together = ($this->pushAll)($files);
    expect($together->error)->toContain('nothing was changed')->toContain("restore backup #{$database->backup_id} from the Backups page to undo both")
        ->and($together->action->message)->toContain('ddev push lifna --skip-db');

    $this->travel(2)->hours();
    expect(($this->pushAll)($files)->error)->not->toContain('--skip-db');
});

test('a push that stops during its backup has changed nothing', function (): void {
    Queue::fake();
    $transfer = ($this->pushAll)();
    $transfer->update(['status' => 'running', 'stage' => 'backup']);
    $transfer->action->forceFill(['heartbeat_at' => now()->subHour()])->save();

    $this->artisan('lifna:sweep-data-transfers')->assertSuccessful();
    expect($transfer->refresh()->status)->toBe('failed')
        ->and($transfer->error)->toContain('Nothing on the site was changed.')
        ->and($this->pod->calls)->toBe([])
        ->and($this->env->fresh()->status)->toBe('active');
});

test('an upload the Pod refuses leaves the site alone', function (): void {
    $this->pod->failures['environment.import'] = ['the database could not be read', ['changed' => false]];
    $transfer = ($this->pushAll)();

    expect($transfer->status)->toBe('failed')
        ->and($transfer->error)->toContain('nothing was changed')
        ->and($this->pod->calls)->not->toContain('environment.restore')
        ->and($this->env->fresh()->status)->toBe('active');
});

test('the backup goes back when the import fails or Drupal does not start', function (Closure $break): void {
    $break($this->pod);
    $transfer = ($this->pushAll)();

    expect($transfer->status)->toBe('failed')
        ->and($transfer->error)->toContain('put back to how it was')
        ->and($this->pod->calls)->toContain('environment.restore')
        ->and($this->env->fresh()->status)->toBe('active')
        ->and($transfer->action->status)->toBe('failed');
})->with([
    'an import that failed part-way' => [fn ($pod): array => $pod->failures['environment.import'] = ['disk full', ['changed' => true]]],
    'an import that never reported back' => [fn ($pod): array => $pod->failures['environment.import'] = ['timed out', []]],
    'a front page that fails' => [fn ($pod): int => $pod->httpStatus = 500],
    'Drupal not starting' => [fn ($pod): string => $pod->bootstrap = ''],
]);

test('a site that could not be put back names the backup to restore', function (): void {
    $this->pod->failures['environment.import'] = ['disk full', ['changed' => true]];
    $this->pod->failures['environment.restore'] = ['still full', []];
    $transfer = ($this->pushAll)();

    expect($transfer->status)->toBe('failed')
        ->and($transfer->error)->toContain("Restore backup #{$transfer->backup_id}")
        ->and($this->env->fresh()->health_message)->toContain('Putting the site back also failed');
});

test('a stage the queue hands out twice runs once', function (): void {
    Queue::fake();
    $transfer = ($this->pushAll)();
    $service = app(DataTransferService::class);
    $service->run($transfer, 'backup');
    $service->run($transfer, 'backup');

    expect($this->pod->calls)->toBe(['environment.backup']);
    Queue::assertPushedOn('backups', RunDataTransferJob::class);
});

test('a push does not start on an environment that is busy', function (): void {
    $started = ($this->push)()->assertCreated();
    $this->storage->receive($started->json('uploads'));
    $this->env->update(['status' => 'deploying']);

    $this->postJson(($this->url)('/' . $started->json('id') . '/complete'))->assertStatus(409);
    $this->env->update(['status' => 'active']);
    $this->postJson(($this->url)('/' . $started->json('id') . '/complete'))->assertStatus(202)->assertJsonPath('status', 'complete');
});

test('the sweep undoes an import that was interrupted', function (): void {
    Queue::fake();
    $transfer = ($this->pushAll)();
    app(DataTransferService::class)->run($transfer, 'backup');
    $transfer->refresh()->update(['status' => 'running']);
    $transfer->action->forceFill(['heartbeat_at' => now()->subHour()])->save();

    $this->artisan('lifna:sweep-data-transfers')->assertSuccessful();
    expect($transfer->refresh()->only(['status', 'stage']))->toBe(['status' => 'queued', 'stage' => 'undo']);

    app(DataTransferService::class)->run($transfer, 'undo');
    expect($transfer->refresh()->status)->toBe('failed')
        ->and($this->pod->calls)->toContain('environment.restore')
        ->and($this->env->fresh()->status)->toBe('active');
});

test('the sweep forgets an upload that was never finished', function (): void {
    ($this->push)();
    $transfer = DataTransfer::firstOrFail();
    $this->travel(25)->hours();
    $this->artisan('lifna:sweep-data-transfers')->assertSuccessful();

    expect($transfer->refresh()->status)->toBe('expired')
        ->and($transfer->archives_deleted_at)->not->toBeNull()
        ->and($this->storage->abandoned)->toBe([$transfer->archives['db']['path']])
        ->and($transfer->action->status)->toBe('failed');
});

test('a pull of production is scrubbed on the Pod', function (): void {
    ($this->production)();
    $id = $this->withToken(($this->token)(['pull']))->postJson(($this->url)(), ['direction' => 'pull', 'kinds' => ['db', 'files']])->assertCreated()->json('id');
    $answer = $this->getJson(($this->url)("/{$id}"))->assertOk()->assertJsonPath('status', 'complete')->assertJsonPath('scrubbed', true);

    expect($answer->json('downloads.db.sha256'))->toBe(hash('sha256', 'archive of db'))
        ->and($answer->json('downloads.files.url'))->toStartWith('https://storage.test/')
        ->and(implode(' ', array_column($this->pod->params['environment.export']['scrub']['rules'], 'sql')))->toContain('users_field_data');

    $this->deleteJson(($this->url)("/{$id}"))->assertOk();
    $transfer = DataTransfer::firstOrFail();
    Storage::disk('s3')->assertMissing($transfer->archives['db']['path']);
    $this->getJson(($this->url)("/{$id}"))->assertOk()->assertJsonMissingPath('downloads');
});

test('a pull of another environment is copied as it is', function (): void {
    $this->withToken(($this->token)(['pull']))->postJson(($this->url)(), ['direction' => 'pull', 'kinds' => ['db']])->assertCreated()->assertJsonPath('scrubbed', false);
    expect($this->pod->params['environment.export'])->not->toHaveKey('scrub');
});

test('older clients get the scrubbed copy from the old address', function (): void {
    ($this->production)();
    $this->withToken(($this->token)(['pull']))
        ->get('/api/ddev/v1/sites/acme/environments/main/pull/database', ['Accept' => 'application/json'])
        ->assertRedirect(app(BackupTransferUrls::class)->download('s3', DataTransfer::firstOrFail()->archives['db']['path'])['url']);
    expect($this->pod->params['environment.export'])->toHaveKey('scrub');
});

test('production never leaves unscrubbed because the Pod is too old to scrub it', function (): void {
    ($this->production)();
    $this->server->update(['capabilities' => [PodBackupService::BACKUP_CAPABILITY]]);
    $this->withToken(($this->token)());

    $this->getJson('/api/ddev/v1/sites/acme/environments/main/pull/database')->assertStatus(409);
    $this->postJson(($this->url)(), ['direction' => 'pull', 'kinds' => ['db']])->assertStatus(409);
    expect($this->pod->calls)->toBe([])->and(Backup::count())->toBe(0);
});

test('only the owner can allow uploads to production, for an hour', function (): void {
    ($this->production)();
    $route = route('environments.data-uploads.store', ['acme', $this->env->id]);
    $this->actingAs(User::factory()->create())->post($route)->assertForbidden();

    $this->actingAs($this->user)->post($route)->assertRedirect();
    expect($this->env->fresh()->acceptsDataUploads())->toBeTrue()
        ->and(Action::where('type', 'audit')->where('message', "Allowed uploads to {$this->env->name} for an hour")->exists())->toBeTrue();
    $this->get(route('exports.create', ['acme', 'tab' => 'import']))->assertOk()->assertSee('Lock Production now');

    $this->travel(61)->minutes();
    expect($this->env->fresh()->acceptsDataUploads())->toBeFalse();

    $this->post($route);
    $this->delete(route('environments.data-uploads.destroy', ['acme', $this->env->id]))->assertRedirect();
    expect($this->env->fresh()->acceptsDataUploads())->toBeFalse();
});

test('uploads can only be allowed on a production environment', function (): void {
    $this->actingAs($this->user)->post(route('environments.data-uploads.store', ['acme', $this->env->id]))->assertNotFound();
});
