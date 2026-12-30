<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\LocalAccessTokenService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function issueDdevToken(User $user, Site $site, Environment $env, array $abilities = ['pull', 'push', 'lifecycle']): string
{
    [, $plainToken] = app(LocalAccessTokenService::class)->issue(
        $user,
        $site,
        $env,
        'DDEV test',
        $abilities,
        now()->addDays(30),
    );

    return $plainToken;
}

function issueAccountDdevToken(User $user, array $abilities = ['pull', 'push', 'lifecycle']): string
{
    [, $plainToken] = app(LocalAccessTokenService::class)->issue(
        $user,
        null,
        null,
        'DDEV account',
        $abilities,
        now()->addDays(30),
    );

    return $plainToken;
}

function createDdevSite(array $siteOverrides = [], array $envOverrides = []): array
{
    $user = User::factory()->create();
    $site = Site::factory()->create(array_merge([
        'user_id' => $user->id,
        'slug' => 'dream-api',
        'db_driver' => 'mariadb',
    ], $siteOverrides));
    $env = Environment::factory()->create(array_merge([
        'site_id' => $site->id,
        'slug' => 'main',
        'name' => 'main',
        'status' => 'active',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ], $envOverrides));

    return [$user, $site, $env];
}

test('DDEV status endpoint accepts a scoped local access token', function (): void {
    [$user, $site, $env] = createDdevSite();
    $plainToken = issueDdevToken($user, $site, $env, ['pull']);

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}")
        ->assertOk()
        ->assertJsonPath('site.slug', 'dream-api')
        ->assertJsonPath('site.db_driver', 'mariadb')
        ->assertJsonPath('environment.slug', 'main')
        ->assertJsonPath('token.abilities', ['pull']);

    $token = LocalAccessToken::first();
    $action = Action::where('type', 'audit')->first();

    expect($token->token_hash)
        ->toHaveLength(64)
        ->not->toContain($plainToken)
        ->and($token->last_used_at)->not->toBeNull()
        ->and($action->metadata['source'])->toBe('ddev_api')
        ->and($action->metadata['ddev_action'])->toBe('status')
        ->and($action->metadata['local_access_token_id'])->toBe($token->id)
        ->and($action->metadata['ip'])->not->toBeEmpty();
});

test('DDEV API rejects anonymous access to every route', function (): void {
    [, $site, $env] = createDdevSite();

    foreach ([
        ['GET', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}"],
        ['GET', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pull/database"],
        ['GET', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pull/files"],
        ['POST', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/database"],
        ['POST', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files"],
        ['POST', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files/chunk"],
        ['POST', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files/complete"],
        ['POST', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/spinup"],
        ['POST', "/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pause"],
        ['GET', '/api/ddev/v1/sites/not-real/environments/main'],
    ] as [$method, $uri]) {
        $this->json($method, $uri)->assertUnauthorized();
    }
});

test('DDEV API rejects wrong environment scopes and expired tokens', function (): void {
    [$user, $site, $env] = createDdevSite();
    $otherEnv = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'develop',
        'status' => 'active',
    ]);
    $plainToken = issueDdevToken($user, $site, $env, ['pull']);
    [, $expiredToken] = app(LocalAccessTokenService::class)->issue(
        $user,
        $site,
        $env,
        'Expired DDEV',
        ['pull'],
        now()->subMinute(),
    );

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$otherEnv->slug}")
        ->assertUnauthorized();

    $this->withToken($expiredToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}")
        ->assertUnauthorized();
});

test('DDEV status endpoint accepts an account-wide local access token for authorised sites', function (): void {
    [$user, $site, $env] = createDdevSite();
    $otherEnv = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'develop',
        'status' => 'active',
    ]);
    $plainToken = issueAccountDdevToken($user, ['pull']);

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}")
        ->assertOk()
        ->assertJsonPath('token.name', 'DDEV account');

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$otherEnv->slug}")
        ->assertOk()
        ->assertJsonPath('environment.slug', 'develop');

    $token = LocalAccessToken::first();

    expect($token->site_id)->toBeNull()
        ->and($token->environment_id)->toBeNull()
        ->and($token->last_used_at)->not->toBeNull();
});

test('DDEV API rejects account-wide local access tokens for unauthorised sites', function (): void {
    [$user] = createDdevSite();
    [, $otherSite, $otherEnv] = createDdevSite([
        'user_id' => User::factory()->create()->id,
        'slug' => 'someone-else',
    ]);
    $plainToken = issueAccountDdevToken($user, ['pull']);

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$otherSite->slug}/environments/{$otherEnv->slug}")
        ->assertForbidden();
});

test('DDEV pull endpoints stream database and files exports', function (): void {
    [$user, $site, $env] = createDdevSite();
    $plainToken = issueDdevToken($user, $site, $env, ['pull']);

    $this->withToken($plainToken)
        ->get("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pull/database", [
            'Accept' => 'application/json',
        ])
        ->assertOk()
        ->assertHeader('content-disposition');

    $this->withToken($plainToken)
        ->get("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pull/files", [
            'Accept' => 'application/json',
        ])
        ->assertOk()
        ->assertHeader('content-disposition');

    $actions = Action::where('type', 'audit')->oldest()->get()->filter(fn ($action): bool => isset($action->metadata['ddev_action']))->values();

    expect($actions)->toHaveCount(2)
        ->and($actions[0]->metadata['ddev_action'])->toBe('pull_database')
        ->and($actions[0]->metadata['bytes'])->toBeGreaterThan(0)
        ->and($actions[1]->metadata['ddev_action'])->toBe('pull_files')
        ->and($actions[1]->metadata['bytes'])->toBeGreaterThan(0);
});

test('DDEV push endpoints restore uploaded database and files', function (): void {
    [$user, $site, $env] = createDdevSite([], ['data_uploads_allowed_until' => now()->addHour()]);
    $plainToken = issueDdevToken($user, $site, $env, ['push']);
    $spy = new DdevApiProvisioningSpy;
    app()->instance(SiteProvisioningService::class, $spy);

    $this->withToken($plainToken)
        ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/database", [
            'database' => UploadedFile::fake()->create('db.sql.gz', 12, 'application/gzip'),
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('ok', true);

    $tmp = storage_path('framework/testing/ddev-safe-tar-' . Str::random(8));
    File::makeDirectory($tmp . '/files', 0755, true);
    file_put_contents($tmp . '/files/example.txt', 'safe');
    $archive = $tmp . '/files.tar.gz';
    (new Process(['tar', '-czf', $archive, '-C', $tmp, 'files']))->mustRun();

    try {
        $this->withToken($plainToken)
            ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files", [
                'files' => new UploadedFile($archive, 'files.tar.gz', 'application/gzip', null, true),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    } finally {
        File::deleteDirectory($tmp);
    }

    $actions = Action::where('type', 'sync')->oldest()->get();

    expect($spy->databaseRestores)->toHaveCount(1)
        ->and($spy->fileRestores)->toHaveCount(1)
        ->and($actions)->toHaveCount(2)
        ->and($actions[0]->metadata['ddev_action'])->toBe('push_database')
        ->and($actions[0]->metadata['bytes'])->toBeGreaterThan(0)
        ->and($actions[1]->metadata['ddev_action'])->toBe('push_files')
        ->and($actions[1]->metadata['bytes'])->toBeGreaterThan(0)
        ->and($spy->installMarkersCleared)->toBe(1)
        ->and($spy->runtimeRepairs)->toBe(1)
        ->and($spy->drushCommands)->toContain('cache:rebuild');
});

test('DDEV database push fails when Drupal cannot bootstrap after restore', function (): void {
    [$user, $site, $env] = createDdevSite([], ['data_uploads_allowed_until' => now()->addHour()]);
    $plainToken = issueDdevToken($user, $site, $env, ['push']);
    $spy = new DdevApiProvisioningSpy;
    $spy->bootstrapSucceeds = false;
    app()->instance(SiteProvisioningService::class, $spy);

    $this->withToken($plainToken)
        ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/database", [
            'database' => UploadedFile::fake()->create('db.sql.gz', 12, 'application/gzip'),
        ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('message', "Drupal didn't start with this data. The code on this environment may not match your local code. Production was put back to how it was before this push.");

    $action = Action::where('type', 'sync')->first();

    // The upload first, then the backup that was taken before it.
    expect($spy->databaseRestores)->toHaveCount(2)
        ->and(gzdecode($spy->databaseRestoreContents[1]))->toContain('DB dump for dream-api/main')
        ->and($spy->drushCommands)->toContain('status --field=bootstrap')
        ->and($env->refresh()->status)->toBe('active')
        ->and($action?->status)->toBe('failed')
        ->and($action?->message)->toContain('was put back');
});

test('DDEV database push accepts chunked uploads', function (): void {
    [$user, $site, $env] = createDdevSite([], ['data_uploads_allowed_until' => now()->addHour()]);
    $plainToken = issueDdevToken($user, $site, $env, ['push']);
    $spy = new DdevApiProvisioningSpy;
    app()->instance(SiteProvisioningService::class, $spy);

    $uploadId = 'upload_' . Str::random(24);
    $chunks = [
        'first database chunk',
        'second database chunk',
        'third database chunk',
    ];

    foreach ($chunks as $index => $contents) {
        $chunkPath = storage_path('framework/testing/ddev-db-chunk-' . $index . '.part');
        file_put_contents($chunkPath, $contents);

        try {
            $this->withToken($plainToken)
                ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/database/chunk", [
                    'upload_id' => $uploadId,
                    'chunk_index' => $index,
                    'chunk_total' => count($chunks),
                    'database_chunk' => new UploadedFile($chunkPath, "{$index}.part", 'application/octet-stream', null, true),
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('chunk_index', $index);
        } finally {
            @unlink($chunkPath);
        }
    }

    $this->withToken($plainToken)
        ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/database/complete", [
            'upload_id' => $uploadId,
            'chunk_total' => count($chunks),
            'size' => strlen(implode('', $chunks)),
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('ok', true);

    expect($spy->databaseRestores)->toHaveCount(1)
        ->and($spy->databaseRestoreContents[0])->toBe(implode('', $chunks))
        ->and($spy->installMarkersCleared)->toBe(1)
        ->and($spy->runtimeRepairs)->toBe(1)
        ->and($spy->drushCommands)->toContain('cache:rebuild');
});

test('DDEV files push accepts chunked uploads', function (): void {
    [$user, $site, $env] = createDdevSite([], ['data_uploads_allowed_until' => now()->addHour()]);
    $plainToken = issueDdevToken($user, $site, $env, ['push']);
    $spy = new DdevApiProvisioningSpy;
    app()->instance(SiteProvisioningService::class, $spy);

    $tmp = storage_path('framework/testing/ddev-files-chunk-' . Str::random(8));
    File::makeDirectory($tmp . '/files', 0755, true);
    file_put_contents($tmp . '/files/example.txt', 'safe');
    $archive = $tmp . '/files.tar.gz';
    (new Process(['tar', '-czf', $archive, '-C', $tmp, 'files']))->mustRun();

    $uploadId = 'upload_' . Str::random(24);
    $contents = file_get_contents($archive);
    $chunks = str_split($contents, 12);

    try {
        foreach ($chunks as $index => $chunkContents) {
            $chunkPath = $tmp . "/{$index}.part";
            file_put_contents($chunkPath, $chunkContents);

            $this->withToken($plainToken)
                ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files/chunk", [
                    'upload_id' => $uploadId,
                    'chunk_index' => $index,
                    'chunk_total' => count($chunks),
                    'files_chunk' => new UploadedFile($chunkPath, "{$index}.part", 'application/octet-stream', null, true),
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('chunk_index', $index);
        }

        $this->withToken($plainToken)
            ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files/complete", [
                'upload_id' => $uploadId,
                'chunk_total' => count($chunks),
                'size' => strlen($contents),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    } finally {
        File::deleteDirectory($tmp);
    }

    expect($spy->fileRestores)->toHaveCount(1)
        ->and($spy->fileRestoreContents[0])->toBe($contents);
});

test('DDEV push requires push ability', function (): void {
    [$user, $site, $env] = createDdevSite();
    $plainToken = issueDdevToken($user, $site, $env, ['pull']);

    $this->withToken($plainToken)
        ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/database", [
            'database' => UploadedFile::fake()->create('db.sql.gz', 12, 'application/gzip'),
        ], ['Accept' => 'application/json'])
        ->assertUnauthorized();
});

test('DDEV files push rejects unsafe tar paths before restore', function (): void {
    [$user, $site, $env] = createDdevSite([], ['data_uploads_allowed_until' => now()->addHour()]);
    $plainToken = issueDdevToken($user, $site, $env, ['push']);
    $spy = new DdevApiProvisioningSpy;
    app()->instance(SiteProvisioningService::class, $spy);

    $tmp = storage_path('framework/testing/ddev-tar-' . Str::random(8));
    File::makeDirectory($tmp, 0755, true);
    file_put_contents($tmp . '/safe.txt', 'unsafe once transformed');
    $archive = $tmp . '/files.tar.gz';
    (new Process([
        'tar',
        '--transform',
        's#safe.txt#../evil.txt#',
        '-czf',
        $archive,
        '-C',
        $tmp,
        'safe.txt',
    ]))->mustRun();

    try {
        $this->withToken($plainToken)
            ->post("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/push/files", [
                'files' => new UploadedFile($archive, 'files.tar.gz', 'application/gzip', null, true),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Files archive contains an unsafe path and was rejected.');

        expect($spy->fileRestores)->toHaveCount(0);
    } finally {
        File::deleteDirectory($tmp);
    }
});

test('DDEV spinup and pause use non-destructive lifecycle provisioning methods', function (): void {
    [$user, $site, $env] = createDdevSite([], ['status' => 'paused']);
    $plainToken = issueDdevToken($user, $site, $env, ['lifecycle']);
    $spy = new DdevApiProvisioningSpy;
    app()->instance(SiteProvisioningService::class, $spy);

    $this->withToken($plainToken)
        ->postJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/spinup")
        ->assertOk()
        ->assertJsonPath('environment.status', 'active');

    $this->withToken($plainToken)
        ->postJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pause")
        ->assertOk()
        ->assertJsonPath('environment.status', 'paused');

    expect($spy->resumes)->toBe(1)
        ->and($spy->pauses)->toBe(1)
        ->and($spy->deletes)->toBe(0);
});

test('site owner can create a scoped local access token from the DDEV export page', function (): void {
    [$user, $site, $env] = createDdevSite();

    $this->actingAs($user)
        ->post(route('sites.local-access-tokens.store', $site->slug), [
            'environment_id' => $env->id,
            'name' => 'Laptop DDEV',
            'abilities' => ['pull', 'push', 'lifecycle'],
            'expires_in_days' => 90,
        ])
        ->assertRedirect()
        ->assertSessionHas('local_access_token.plain');

    $token = LocalAccessToken::first();

    expect($token->name)->toBe('Laptop DDEV')
        ->and($token->site_id)->toBe($site->id)
        ->and($token->environment_id)->toBe($env->id)
        ->and($token->abilities)->toBe(['pull', 'push', 'lifecycle'])
        ->and($token->token_hash)->toHaveLength(64)
        ->and($token->expires_at)->not->toBeNull();
});

test('DDEV export page shows one-time token separately from connect command', function (): void {
    config()->set('app.url', 'https://cloud.lifna.io');
    [$user, $site, $env] = createDdevSite();

    $this->actingAs($user)
        ->withSession([
            'local_access_token' => [
                'plain' => 'lft_visible_once',
                'name' => 'Laptop DDEV',
                'site_slug' => $site->slug,
                'environment_slug' => $env->slug,
                'abilities' => ['pull', 'push', 'lifecycle'],
                'expires_at' => now()->addDays(90)->toDayDateTimeString(),
            ],
        ])
        ->get(route('exports.create', $site->slug))
        ->assertOk()
        ->assertSee('Copy this token now')
        ->assertSee('lft_visible_once')
        ->assertDontSee('Account-wide token (all sites you can access)')
        ->assertSee("ddev lifna connect --site={$site->slug} --environment={$env->slug}", false)
        ->assertSee('--base-url=https://cloud.lifna.io', false)
        ->assertDontSee('--base-url=https://cloud.lifna.io --dev', false)
        ->assertDontSee('ddev config --web-environment-add', false)
        ->assertDontSee('LIFNA_TOKEN=lft_visible_once', false);
});

test('site owner can revoke a scoped local access token', function (): void {
    [$user, $site, $env] = createDdevSite();
    $plainToken = issueDdevToken($user, $site, $env, ['pull']);
    $token = LocalAccessToken::first();

    $this->actingAs($user)
        ->delete(route('sites.local-access-tokens.destroy', [$site->slug, $token]))
        ->assertRedirect();

    expect($token->fresh()->revoked_at)->not->toBeNull();

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}")
        ->assertUnauthorized();
});

test('site owner can revoke their account-wide local access token', function (): void {
    [$user, $site, $env] = createDdevSite();
    $plainToken = issueAccountDdevToken($user, ['pull']);
    $token = LocalAccessToken::first();

    $this->actingAs($user)
        ->delete(route('sites.local-access-tokens.destroy', [$site->slug, $token]))
        ->assertRedirect();

    expect($token->fresh()->revoked_at)->not->toBeNull();

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}")
        ->assertUnauthorized();
});

test('a refused pull says why instead of failing with a server error', function (): void {
    [$user, $site, $env] = createDdevSite([], ['status' => 'paused']);
    $plainToken = issueDdevToken($user, $site, $env, ['pull']);

    $this->withToken($plainToken)
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pull/database")
        ->assertStatus(409)
        ->assertJsonPath('message', 'main is paused. Start it with `ddev lifna spinup`, then pull again.');
});

test('a DDEV pull does not email the person who ran it', function (): void {
    Notification::fake();
    [$user, $site, $env] = createDdevSite();

    $this->withToken(issueDdevToken($user, $site, $env, ['pull']))
        ->get("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pull/database", ['Accept' => 'application/json'])
        ->assertOk();

    Notification::assertNothingSent();
});

test('an older add-on pushing to a Pod is told to update before anything is uploaded', function (): void {
    [$user, $site, $env] = createDdevSite();
    $env->update(['server_id' => Server::factory()->create()->id]);
    $this->withToken(issueDdevToken($user, $site, $env, ['push']));

    foreach (['push/database', 'push/database/chunk', 'push/database/complete', 'push/files', 'push/files/chunk', 'push/files/complete'] as $path) {
        $this->postJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/{$path}")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Your copy of the DDEV add-on is too old to push to this environment. Update it with `ddev add-on get lifnaio/ddev-lifna`, then push again. Nothing was changed.');
    }

    expect(Action::where('type', 'sync')->count())->toBe(0);
});

test('a pause that throws leaves nothing stuck', function (): void {
    [$user, $site, $env] = createDdevSite();
    app()->instance(SiteProvisioningService::class, new class extends DdevApiProvisioningSpy
    {
        #[Override]
        public function pauseEnvironment(Environment $env): array
        {
            throw new RuntimeException('secret detail');
        }
    });

    $this->withToken(issueDdevToken($user, $site, $env, ['lifecycle']))
        ->postJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}/pause")
        ->assertStatus(422)
        ->assertDontSee('secret detail');

    expect($env->fresh()->status)->toBe('active')
        ->and(Action::where('type', 'restart')->first()->status)->toBe('failed');
});

test('an invalid token cannot tell a real site from a made-up one', function (): void {
    [$user, $site, $env] = createDdevSite();

    $this->withToken('lft_wrong');
    $this->getJson("/api/ddev/v1/sites/{$site->slug}/environments/{$env->slug}")->assertUnauthorized();
    $this->getJson('/api/ddev/v1/sites/made-up/environments/main')->assertUnauthorized();

    $this->withToken(issueDdevToken($user, $site, $env, ['pull']))
        ->getJson("/api/ddev/v1/sites/{$site->slug}/environments/made-up")
        ->assertNotFound();
});

test('the DDEV tab lists projects with a way to revoke the ones that still work', function (): void {
    [$user, $site, $env] = createDdevSite();
    $tokens = app(LocalAccessTokenService::class);
    [$active] = $tokens->issue($user, $site, $env, 'Work laptop', ['pull'], now()->addDays(30));
    $tokens->issue($user, $site, $env, 'Expired laptop', ['pull'], now()->subDay());
    [$revoked] = $tokens->issue($user, $site, $env, 'Lost laptop', ['pull'], now()->addDays(30));
    $tokens->revoke($revoked);

    $this->actingAs($user)
        ->get(route('exports.create', $site->slug))
        ->assertOk()
        ->assertSee('Work laptop')
        ->assertSee(route('sites.local-access-tokens.destroy', [$site->slug, $active]), false)
        ->assertSeeInOrder(['Lost laptop', 'Revoked', 'Expired laptop', 'Expired'])
        ->assertDontSee(route('sites.local-access-tokens.destroy', [$site->slug, $revoked]) . '"', false);
});

class DdevApiProvisioningSpy extends MockSiteProvisioningService
{
    public array $databaseRestores = [];

    public array $databaseRestoreContents = [];

    public array $fileRestores = [];

    public array $fileRestoreContents = [];

    public int $resumes = 0;

    public int $pauses = 0;

    public int $deletes = 0;

    public array $drushCommands = [];

    public int $installMarkersCleared = 0;

    public int $runtimeRepairs = 0;

    public bool $bootstrapSucceeds = true;

    #[Override]
    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        $this->databaseRestores[] = [$env->id, $inputPath];
        $this->databaseRestoreContents[] = file_get_contents($inputPath);

        return ['success' => true, 'output' => 'database restored', 'exit_code' => 0];
    }

    #[Override]
    public function restoreFiles(Environment $env, string $inputPath): array
    {
        $this->fileRestores[] = [$env->id, $inputPath];
        $this->fileRestoreContents[] = file_get_contents($inputPath);

        return ['success' => true, 'output' => 'files restored', 'exit_code' => 0];
    }

    #[Override]
    public function runDrushCommand(Environment $env, string $command): array
    {
        $this->drushCommands[] = $command;

        if ($command === 'status --field=bootstrap') {
            return [
                'success' => $this->bootstrapSucceeds,
                'output' => $this->bootstrapSucceeds ? 'Successful' : 'Failed to connect to database',
                'exit_code' => $this->bootstrapSucceeds ? 0 : 1,
            ];
        }

        return ['success' => true, 'output' => 'drush ok', 'exit_code' => 0];
    }

    #[Override]
    public function clearInstallPendingMarker(Environment $env): void
    {
        $this->installMarkersCleared++;
    }

    #[Override]
    public function repairRuntimeConfig(Environment $env): array
    {
        $this->runtimeRepairs++;

        return ['success' => true, 'output' => 'runtime repaired', 'exit_code' => 0];
    }

    #[Override]
    public function resumeEnvironment(Site $site, Environment $env): array
    {
        $this->resumes++;

        return ['success' => true, 'output' => 'resumed', 'exit_code' => 0];
    }

    #[Override]
    public function pauseEnvironment(Environment $env): array
    {
        $this->pauses++;

        return ['success' => true, 'output' => 'paused', 'exit_code' => 0];
    }

    #[Override]
    public function deleteEnvironment(Environment $env): bool
    {
        $this->deletes++;

        return true;
    }
}
