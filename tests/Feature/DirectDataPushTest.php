<?php

declare(strict_types=1);

use App\Exceptions\DataTransferRefused;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\DirectDataPush;
use App\Services\LocalAccessTokenService;
use App\Services\MockSiteProvisioningService;
use App\Services\PodBackupService;
use App\Services\SiteProvisioningService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

class DirectPushServer extends MockSiteProvisioningService
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, bool> */
    public array $fails = [];

    public bool $restoreThrows = false;

    public ?string $dump = null;

    #[Override]
    public function dumpDatabase(Environment $env, string $outputPath): array
    {
        $this->calls[] = 'backup';
        if ($this->fails['backup'] ?? false) {
            return ['success' => false, 'output' => 'disk full', 'exit_code' => 1];
        }
        parent::dumpDatabase($env, $outputPath);
        if ($this->dump !== null) {
            file_put_contents($outputPath, $this->dump);
        }

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    #[Override]
    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        return $this->restore('db', (string) file_get_contents($inputPath));
    }

    #[Override]
    public function restoreFiles(Environment $env, string $inputPath): array
    {
        return $this->restore('files', (string) file_get_contents($inputPath));
    }

    #[Override]
    public function runDrushCommand(Environment $env, string $command): array
    {
        return ['success' => true, 'output' => 'Successful', 'exit_code' => 0];
    }

    #[Override]
    public function runHealthCheck(Environment $env): array
    {
        return ['success' => true, 'http_status' => ($this->fails['front page'] ?? false) ? 500 : 200] + parent::runHealthCheck($env);
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    private function restore(string $kind, string $contents): array
    {
        $what = $contents === 'upload' ? 'upload' : 'backup';
        $this->calls[] = "{$kind} from {$what}";
        if ($this->restoreThrows && $what === 'upload') {
            throw new RuntimeException('connection lost');
        }
        $failed = $this->fails["{$kind} {$what}"] ?? false;

        return ['success' => ! $failed, 'output' => $failed ? 'syntax error' : '', 'exit_code' => $failed ? 1 : 0];
    }
}

beforeEach(function (): void {
    config(['lifna.backups_path' => sys_get_temp_dir() . '/lifna-direct-' . uniqid(), 'lifna.backup.enabled' => false]);
    $this->owner = User::factory()->create();
    $this->site = Site::factory()->create(['user_id' => $this->owner->id, 'slug' => 'acme', 'db_driver' => 'mariadb']);
    $this->env = Environment::factory()->create(['site_id' => $this->site->id, 'slug' => 'main', 'name' => 'main', 'type' => 'production', 'status' => 'active', 'data_uploads_allowed_until' => now()->addHour()]);
    $this->server = new DirectPushServer;
    app()->instance(SiteProvisioningService::class, $this->server);
    $this->upload = tempnam(sys_get_temp_dir(), 'up');
    file_put_contents($this->upload, 'upload');
    $this->action = Action::create(['site_id' => $this->site->id, 'environment_id' => $this->env->id, 'type' => 'sync', 'status' => 'running', 'started_at' => now(), 'metadata' => ['ddev_action' => 'push_database']]);
    $this->push = fn (string $kind = 'db') => app(DirectDataPush::class)->replace($this->env->refresh(), $this->action, $kind, $this->upload);
});

afterEach(function (): void {
    File::deleteDirectory(config('lifna.backups_path'));
    @unlink($this->upload);
});

test('a push away from a Pod takes a checked backup before it changes anything', function (string $kind): void {
    ($this->push)($kind);

    $backup = Backup::sole();
    expect($this->server->calls)->toBe(['backup', "{$kind} from upload"])
        ->and($backup->status)->toBe('complete')
        ->and($backup->type)->toBe('pre_sync')
        ->and($backup->verified_at)->not->toBeNull()
        ->and($this->action->refresh()->status)->toBe('success')
        ->and($this->action->message)->toContain("Backup #{$backup->id} was taken first")
        ->and($this->env->refresh()->status)->toBe('active');
})->with(['db', 'files']);

test('nothing is replaced without a backup that can be read back', function (Closure $break, string $reason): void {
    $break($this->server);

    expect(fn () => ($this->push)())->toThrow(DataTransferRefused::class, $reason)
        ->and($this->server->calls)->toBe(['backup'])
        ->and($this->action->refresh()->status)->toBe('failed')
        ->and($this->env->refresh()->status)->toBe('active');
})->with([
    'it failed' => [fn (DirectPushServer $server): bool => $server->fails['backup'] = true, 'The backup taken before the import failed, so nothing was changed'],
    'it is damaged' => [fn (DirectPushServer $server): string => $server->dump = 'not a backup', 'could not be read back, so nothing was changed'],
]);

test('the backup goes back when the import fails', function (string $kind, Closure $break): void {
    $break($this->server);

    expect(fn () => ($this->push)($kind))->toThrow(DataTransferRefused::class, 'Production was put back to how it was before this push.')
        ->and($this->server->calls)->toBe(['backup', "{$kind} from upload", "{$kind} from backup"])
        ->and($this->env->refresh()->status)->toBe('active')
        ->and($this->env->health_message)->toBeNull();
})->with([
    'a bad database' => ['db', fn (DirectPushServer $server): bool => $server->fails['db upload'] = true],
    'bad files' => ['files', fn (DirectPushServer $server): bool => $server->fails['files upload'] = true],
    'files that break the front page' => ['files', fn (DirectPushServer $server): bool => $server->fails['front page'] = true],
    'a broken front page' => ['db', fn (DirectPushServer $server): bool => $server->fails['front page'] = true],
    'a lost connection' => ['db', fn (DirectPushServer $server): bool => $server->restoreThrows = true],
]);

test('a site that could not be put back says which backup to restore', function (): void {
    $this->server->fails = ['db upload' => true, 'db backup' => true];

    expect(fn () => ($this->push)())->toThrow(DataTransferRefused::class, 'Putting the site back also failed');

    expect($this->env->refresh()->health_message)->toContain('Restore backup #' . Backup::sole()->id . ' from the Backups page')
        ->and($this->action->refresh()->message)->toContain('Restore backup #');
});

test('a push does not start on an environment that is busy or paused', function (string $status, string $message): void {
    $this->env->update(['status' => $status]);

    expect(fn () => ($this->push)())->toThrow(DataTransferRefused::class, $message)
        ->and($this->server->calls)->toBe([])
        ->and($this->env->refresh()->status)->toBe($status);
})->with([['deploying', 'Production is busy'], ['paused', 'Production is paused']]);

test('a locked Production refuses every older upload address on the server', function (string $path): void {
    $this->env->update(['data_uploads_allowed_until' => now()->subMinute()]);
    [, $token] = app(LocalAccessTokenService::class)->issue($this->owner, $this->site, $this->env, 'Laptop', ['pull', 'push']);
    $file = UploadedFile::fake()->create('upload.gz', 1);

    $this->withToken($token)->post("/api/ddev/v1/sites/acme/environments/main/{$path}", [
        'database' => $file, 'files' => $file, 'database_chunk' => $file, 'files_chunk' => $file, 'upload_id' => str_repeat('a', 20), 'chunk_index' => 0, 'chunk_total' => 1,
    ], ['Accept' => 'application/json'])->assertForbidden()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Uploads to Production are off, so nothing was changed.'));

    expect($this->server->calls)->toBe([]);
})->with(['push/database', 'push/database/chunk', 'push/database/complete', 'push/files', 'push/files/chunk', 'push/files/complete']);

test('Production can not be opened for uploads while it can not be backed up', function (): void {
    $this->env->update(['data_uploads_allowed_until' => null]);
    $this->mock(PodBackupService::class, function ($pods): void {
        $pods->shouldReceive('blockerFor')->andReturn('This Pod runs an older agent without backups.');
        $pods->shouldReceive('handles')->andReturn(true);
        $pods->shouldReceive('canCopyParts')->andReturn(true);
    });

    $this->actingAs($this->owner)->post(route('environments.data-uploads.store', ['acme', $this->env->id]))
        ->assertSessionHas('error', "Lifna can't back up Production at the moment, so its data can't be replaced. Its Backups page says why.");
    expect($this->env->refresh()->data_uploads_allowed_until)->toBeNull();

    $this->actingAs($this->owner)->get(route('exports.create', ['acme', 'tab' => 'import']))->assertOk()
        ->assertSee('data-no-recovery', false)->assertDontSee('LIFNA_CONFIRM_PUSH');
});

test('Import and Backups agree about the latest checked backup', function (): void {
    $this->actingAs($this->owner)->get(route('exports.create', ['acme', 'tab' => 'import']))->assertOk()
        ->assertSee('There is no earlier checked one yet.')->assertDontSee('Not taken');

    ($this->push)();

    $this->actingAs($this->owner)->get(route('exports.create', ['acme', 'tab' => 'import']))->assertOk()
        ->assertSee(Backup::sole()->created_at->format('j M Y, H:i'));
    $this->actingAs($this->owner)->get(route('sites.backups', 'acme'))->assertOk()->assertSee('Checksum verified');
});

test('only a site people visit warns about them, and only a move promises they notice nothing', function (): void {
    $page = fn (array $query = []): string => (string) $this->actingAs($this->owner)->get(route('exports.create', ['acme', 'tab' => 'import', ...$query]))->assertOk()->getContent();
    $this->site->update(['type' => 'github']);
    $this->env->update(['drupal_installed_at' => null]);
    expect($page())->toContain('data-moving-in')->not->toContain('data-live-warning');

    SiteDomain::factory()->create(['site_id' => $this->site->id, 'verified' => true]);
    expect($page())->toContain('data-live-warning')->not->toContain('data-moving-in')->not->toContain('DNS record');

    Environment::factory()->create(['site_id' => $this->site->id, 'slug' => 'develop', 'name' => 'Test', 'type' => 'development']);
    expect($page(['env' => 'develop']))->toContain('Production is not touched')->not->toContain('data-live-warning')->not->toContain('DNS record');
});

test('a push that was interrupted names the backup that undoes it', function (): void {
    $this->env->update(['status' => 'syncing']);
    $this->action->update(['metadata' => ['ddev_action' => 'push_database', 'backup_id' => 41]]);
    Action::whereKey($this->action->id)->update(['updated_at' => now()->subHour()]);

    $this->artisan('lifna:sweep-stale-actions')->assertSuccessful();

    expect($this->env->refresh()->status)->toBe('active')
        ->and($this->env->health_message)->toContain('Restore backup #41 from the Backups page')
        ->and($this->action->refresh()->message)->toContain('Restore backup #41');
});

test('a first import works with no earlier backup, and a failed one leaves the site as empty as it was', function (): void {
    expect(Backup::count())->toBe(0);
    $this->env->update(['drupal_installed_at' => null]);
    $this->server->fails['db upload'] = true;
    expect(fn () => ($this->push)())->toThrow(DataTransferRefused::class, 'was put back to how it was before this push.')
        ->and($this->server->calls)->toBe(['backup', 'db from upload', 'db from backup']);

    $this->server->fails = [];
    $this->action->update(['status' => 'running']);
    ($this->push)();
    expect($this->action->refresh()->status)->toBe('success')
        ->and(Backup::whereNotNull('verified_at')->count())->toBe(2);
});

test('files that fail after their database say the two no longer match, and how to undo both', function (): void {
    $this->action->update(['user_id' => $this->owner->id]);
    ($this->push)('db');
    $database = Backup::sole();
    $files = Action::create(['site_id' => $this->site->id, 'environment_id' => $this->env->id, 'user_id' => $this->owner->id, 'type' => 'sync', 'status' => 'running', 'started_at' => now()]);
    $this->server->fails['files upload'] = true;
    $this->action = $files;

    expect(fn () => ($this->push)('files'))->toThrow(DataTransferRefused::class, "restore backup #{$database->id} from the Backups page to undo both");
    expect($files->refresh()->message)->toContain('The database you pushed just before is still in place')->toContain('ddev push lifna --skip-db');
});
