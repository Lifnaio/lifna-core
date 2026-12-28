<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\RestoreBackupJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SupportAccessEvent;
use App\Models\SupportAccessGrant;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\LocalAccessTokenService;
use App\Services\SupportAccess;
use App\Services\TeamService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->owner = User::factory()->create();
    $this->site = Site::factory()->for($this->owner)->create(['slug' => 'acme', 'name' => 'Acme']);
    $this->env = Environment::factory()->for($this->site)->create(['slug' => 'main', 'type' => 'production', 'status' => 'active']);
    $this->admin = User::factory()->create(['account_type' => 'admin', 'name' => 'Ada Admin']);
    $this->admin->assignRole('admin');
});

function allowSupport(Site $site, User $by, int $hours = 24): SupportAccessGrant
{
    return app(SupportAccess::class)->grant($site, $by, $hours);
}

test('an administrator cannot open a customer site that has not allowed it', function (string $route, array $extra): void {
    $this->actingAs($this->admin)->get(route($route, ['acme', ...$extra]))->assertForbidden();
    expect(SupportAccessEvent::count())->toBe(0);
})->with([
    ['sites.show', []], ['sites.settings', []], ['sites.env-vars', []], ['sites.backups', []], ['sites.radar', []], ['sites.usage', []],
    ['exports.create', []], ['deployments.index', []], ['actions.index', []], ['security-updates.index', []], ['sites.support-access', []],
    ['environments.show', ['main']], ['environments.env-vars', ['main']], ['environments.export-env-vars', ['main']],
    ['environments.db-console', ['main']], ['environments.drupal-logs', ['main']],
]);

test('a customer allows access for a set time and it stops by itself', function (): void {
    $this->actingAs($this->owner)->post(route('sites.support-access.store', 'acme'), ['hours' => 1, 'note' => 'Checkout is broken'])
        ->assertRedirect(route('sites.support-access', 'acme'));
    expect(Action::where('type', 'audit')->sole()->site_id)->toBe($this->site->id);

    $this->actingAs($this->admin)->get(route('sites.show', 'acme'))->assertOk()->assertSee("helping on a customer's site");
    $this->get(route('admin.sites.show', $this->site))->assertOk()->assertSee('Checkout is broken');

    $this->travel(61)->minutes();
    $this->get(route('sites.show', 'acme'))->assertForbidden();
});

test('a customer can end access early', function (): void {
    allowSupport($this->site, $this->owner);
    $this->actingAs($this->owner)->get(route('sites.show', 'acme'))->assertOk()->assertSee('Lifna support can open this site until');
    $this->delete(route('sites.support-access.destroy', 'acme'))->assertRedirect();

    $this->actingAs($this->admin)->get(route('sites.show', 'acme'))->assertForbidden();
    expect(SupportAccessGrant::sole()->ended_by_id)->toBe($this->owner->id);
});

test('allowing access again replaces the time chosen before', function (): void {
    allowSupport($this->site, $this->owner, 168);
    allowSupport($this->site, $this->owner, 1);

    expect(SupportAccessGrant::query()->active()->count())->toBe(1);
    $this->travel(2)->hours();
    expect($this->admin->can('view', $this->site))->toBeFalse();
});

test('only offered times are accepted', function (mixed $hours): void {
    $this->actingAs($this->owner)->post(route('sites.support-access.store', 'acme'), ['hours' => $hours])->assertSessionHasErrors('hours');
    expect(SupportAccessGrant::count())->toBe(0);
})->with([0, 2, 9000, null]);

test('an administrator cannot let themselves in, stay longer, delete the site or take it over', function (): void {
    $this->actingAs($this->admin)->post(route('sites.support-access.store', 'acme'), ['hours' => 24])->assertForbidden();
    allowSupport($this->site, $this->owner, 1);
    $team = app(TeamService::class)->create($this->admin, 'Mine');

    $this->post(route('sites.support-access.store', 'acme'), ['hours' => 168])->assertForbidden();
    $this->delete(route('sites.destroy', 'acme'))->assertForbidden();
    $this->patch(route('sites.team.update', 'acme'), ['team_id' => $team->id])->assertForbidden();

    expect($this->site->fresh()->team_id)->toBeNull()->and(SupportAccessGrant::count())->toBe(1);
});

test('access covers one site and only administrators', function (): void {
    $other = Site::factory()->for($this->owner)->create();
    allowSupport($this->site, $this->owner);

    expect($this->admin->can('update', $this->site))->toBeTrue()
        ->and($this->admin->can('view', $other))->toBeFalse()
        ->and(User::factory()->create()->can('view', $this->site))->toBeFalse();
});

test('a team viewer can read the log but not allow access', function (): void {
    $viewer = User::factory()->create();
    $team = app(TeamService::class)->create($this->owner, 'Acme');
    $team->members()->attach($viewer->id, ['role' => TeamRole::Viewer]);
    $this->site->update(['team_id' => $team->id]);

    $this->actingAs($viewer)->get(route('sites.support-access', 'acme'))->assertOk()->assertDontSee('Allow access for');
    $this->post(route('sites.support-access.store', 'acme'), ['hours' => 1])->assertForbidden();
});

test('the customer sees what was opened and what was done', function (): void {
    allowSupport($this->site, $this->owner);
    $this->actingAs($this->admin);
    $this->get(route('environments.show', ['acme', 'main']))->assertOk();
    $this->get(route('environments.show', ['acme', 'main']))->assertOk();
    $this->post(route('environments.db-console.run', ['acme', 'main']), ['sql' => 'select 1'])->assertOk();

    $viewed = SupportAccessEvent::where('is_change', false)->sole();
    expect($viewed->description)->toBe('Environment (main)')->and($viewed->times)->toBe(2)
        ->and(SupportAccessEvent::where('is_change', true)->sole()->description)->toBe('Database query (main)');

    $this->actingAs($this->owner)->get(route('sites.support-access', 'acme'))->assertOk()
        ->assertSeeInOrder(['Database query (main)', 'Ada Admin, Lifna', 'Environment (main)', '2 times']);
});

test('nothing is shown when the log cannot be written', function (): void {
    allowSupport($this->site, $this->owner);
    Schema::drop('support_access_events');

    $this->actingAs($this->admin)->get(route('sites.show', 'acme'))->assertServerError();
});

test('a token an administrator made stops working when access ends', function (): void {
    allowSupport($this->site, $this->owner);
    [, $token] = app(LocalAccessTokenService::class)->issue($this->admin, $this->site, $this->env, 'Help', ['pull'], now()->addDays(90));
    $url = route('api.ddev.environments.status', ['acme', 'main']);

    $this->withToken($token)->getJson($url)->assertOk();
    expect(SupportAccessEvent::count())->toBe(1);

    app(SupportAccess::class)->end($this->site, $this->owner);
    $this->withToken($token)->getJson($url)->assertForbidden();
});

test('an administrator uses their own sites as before and nothing is logged', function (): void {
    $own = Site::factory()->for($this->admin)->create(['slug' => 'own-site']);

    $this->actingAs($this->admin)->get(route('sites.show', 'own-site'))->assertOk();
    $this->get(route('sites.settings', 'own-site'))->assertOk();
    expect($this->admin->can('delete', $own))->toBeTrue()->and(SupportAccessEvent::count())->toBe(0);
});

test('the admin and support pages say whether access is allowed without logging a visit', function (): void {
    $ticket = SupportTicket::create(['user_id' => $this->owner->id, 'site_id' => $this->site->id, 'subject' => 'Help', 'message' => 'Please', 'type' => 'general']);
    $this->actingAs($this->owner)->get(route('support.show', $ticket))->assertOk()->assertSee(route('sites.support-access', 'acme'));

    $this->actingAs($this->admin)->get(route('admin.support.show', $ticket))->assertOk()->assertSee('Not allowed');
    $this->get(route('admin.sites.show', $this->site))->assertOk()->assertSee("You can't open this site", false)->assertDontSee(route('sites.show', 'acme') . '"', false);

    allowSupport($this->site, $this->owner);
    $this->get(route('admin.support.show', $ticket))->assertOk()->assertSee('Allowed until');
    $this->get(route('admin.sites.show', $this->site))->assertOk()->assertSee('Open site');
    expect(SupportAccessEvent::count())->toBe(0);
});

test('a backup is only restored to the site it came from', function (): void {
    Queue::fake();
    $elsewhere = Environment::factory()->for(Site::factory()->create())->create();
    $backup = Backup::create(['site_id' => $elsewhere->site_id, 'environment_id' => $elsewhere->id, 'type' => 'manual', 'status' => 'complete', 'storage_disk' => 'local']);

    $this->actingAs($this->owner)->post(route('backups.restore', ['acme', $backup->id]), ['target_environment_id' => $this->env->id, 'confirmed' => 1])
        ->assertNotFound();
    Queue::assertNotPushed(RestoreBackupJob::class);
    expect(fn () => app(App\Services\BackupService::class)->restoreBackup($backup, $this->env))->toThrow(InvalidArgumentException::class);
});
