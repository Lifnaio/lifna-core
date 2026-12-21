<?php

use App\Enums\TeamRole;
use App\Models\Site;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use App\Services\TeamService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

function teamWith(User $owner, array $members = []): Team
{
    $team = app(TeamService::class)->create($owner, 'Acme web team');

    foreach ($members as $role => $member) {
        $team->members()->attach($member->id, ['role' => TeamRole::from($role)]);
    }

    return $team;
}

test('creating a team makes the creator its owner and switches to it', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('teams.store'), ['name' => 'Acme web team'])
        ->assertRedirect(route('teams.show', 'acme-web-team'));

    $team = Team::where('slug', 'acme-web-team')->firstOrFail();
    expect($team->roleOf($user))->toBe(TeamRole::Owner)
        ->and(session('current_team_id'))->toBe($team->id);
});

test('team slugs stay unique', function (): void {
    $user = User::factory()->create();
    $first = app(TeamService::class)->create($user, 'Acme');
    $second = app(TeamService::class)->create($user, 'Acme');

    expect($first->slug)->toBe('acme')
        ->and($second->slug)->toBe('acme-2');
});

test('sites list shows only the current team or personal sites', function (): void {
    $user = User::factory()->create();
    $team = teamWith($user);
    Site::factory()->create(['user_id' => $user->id, 'name' => 'Personal Blog']);
    Site::factory()->create(['user_id' => User::factory(), 'team_id' => $team->id, 'name' => 'Team Shop']);

    $this->actingAs($user)->get(route('sites.index'))
        ->assertSee('Personal Blog')
        ->assertDontSee('Team Shop');

    $this->post(route('teams.switch', $team));

    $this->get(route('sites.index'))
        ->assertSee('Team Shop')
        ->assertDontSee('Personal Blog');
});

test('switching to a team you are not in is refused', function (): void {
    $user = User::factory()->create();
    $team = teamWith(User::factory()->create());

    $this->actingAs($user)->post(route('teams.switch', $team))->assertForbidden();
});

test('new sites belong to the current team', function (): void {
    Spatie\Permission\Models\Role::findOrCreate('customer');
    $user = User::factory()->create();
    $user->assignRole('customer');
    $team = teamWith($user);

    $this->actingAs($user)->post(route('teams.switch', $team));
    $this->post('/sites', ['name' => 'Team Site', 'slug' => 'team-site', 'type' => 'new']);

    expect(Site::where('slug', 'team-site')->value('team_id'))->toBe($team->id);
});

test('viewers cannot create sites in a team', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $team = teamWith($owner, ['viewer' => $viewer]);

    $this->actingAs($viewer)->post(route('teams.switch', $team));
    $this->post('/sites', ['name' => 'Nope', 'slug' => 'nope-site', 'type' => 'new'])->assertForbidden();

    expect(Site::where('slug', 'nope-site')->exists())->toBeFalse();
});

test('team roles decide what members can do with team sites', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $developer = User::factory()->create();
    $viewer = User::factory()->create();
    $outsider = User::factory()->create();
    $team = teamWith($owner, ['admin' => $admin, 'developer' => $developer, 'viewer' => $viewer]);
    $site = Site::factory()->create(['user_id' => $developer->id, 'team_id' => $team->id]);

    expect($viewer->can('view', $site))->toBeTrue()
        ->and($viewer->can('update', $site))->toBeFalse()
        ->and($viewer->can('deploy', $site))->toBeFalse()
        ->and($developer->can('update', $site))->toBeTrue()
        ->and($developer->can('deploy', $site))->toBeTrue()
        ->and($developer->can('delete', $site))->toBeFalse()
        ->and($admin->can('delete', $site))->toBeTrue()
        ->and($owner->can('delete', $site))->toBeTrue()
        ->and($outsider->can('view', $site))->toBeFalse();
});

test('removing someone from a team locks them out of sites they created there', function (): void {
    $owner = User::factory()->create();
    $developer = User::factory()->create();
    $team = teamWith($owner, ['developer' => $developer]);
    $site = Site::factory()->create(['user_id' => $developer->id, 'team_id' => $team->id]);

    $this->actingAs($owner)->delete(route('teams.members.destroy', [$team, $developer]))->assertRedirect();

    expect($team->hasMember($developer))->toBeFalse()
        ->and($developer->fresh()->can('view', $site))->toBeFalse();
});

test('an invitation emails a link that adds the person with the chosen role', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $team = teamWith($owner);
    $invitee = User::factory()->create(['email' => 'dev@example.com']);

    $this->actingAs($owner)->post(route('teams.invitations.store', $team), ['email' => 'Dev@Example.com', 'role' => 'developer'])
        ->assertSessionHasNoErrors();

    $token = null;
    Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function (object $notification, $channels, $notifiable) use (&$token): bool {
        $token = (fn () => $this->token)->call($notification);

        return $notifiable->routes['mail'] === 'dev@example.com';
    });

    $this->actingAs($invitee)->get(route('team-invitations.show', $token))->assertSee('Join Acme web team');
    $this->post(route('team-invitations.accept', $token))->assertRedirect(route('sites.index'));

    expect($team->roleOf($invitee))->toBe(TeamRole::Developer)
        ->and(TeamInvitation::first()->accepted_at)->not->toBeNull();

    $this->post(route('team-invitations.accept', $token))->assertNotFound();
});

test('an invitation cannot be accepted from a different account', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $team = teamWith($owner);
    $invitation = $team->invitations()->create([
        'email' => 'dev@example.com',
        'role' => TeamRole::Developer,
        'token_hash' => hash('sha256', 'secret-token'),
        'invited_by' => $owner->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs(User::factory()->create())->post(route('team-invitations.accept', 'secret-token'))->assertSessionHasErrors('invitation');

    expect($invitation->fresh()->accepted_at)->toBeNull();
});

test('expired invitations are refused', function (): void {
    $owner = User::factory()->create();
    $team = teamWith($owner);
    $invitee = User::factory()->create(['email' => 'late@example.com']);
    $team->invitations()->create([
        'email' => 'late@example.com',
        'role' => TeamRole::Viewer,
        'token_hash' => hash('sha256', 'old-token'),
        'expires_at' => now()->subMinute(),
    ]);

    $this->actingAs($invitee)->get(route('team-invitations.show', 'old-token'))->assertSee('expired');
    $this->post(route('team-invitations.accept', 'old-token'))->assertNotFound();
});

test('admins cannot invite, promote or remove owners', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $developer = User::factory()->create();
    $team = teamWith($owner, ['admin' => $admin, 'developer' => $developer]);

    $this->actingAs($admin)->post(route('teams.invitations.store', $team), ['email' => 'x@example.com', 'role' => 'owner'])->assertForbidden();
    $this->patch(route('teams.members.update', [$team, $developer]), ['role' => 'owner'])->assertForbidden();
    $this->delete(route('teams.members.destroy', [$team, $owner]))->assertForbidden();

    $this->patch(route('teams.members.update', [$team, $developer]), ['role' => 'viewer'])->assertRedirect();
    expect($team->roleOf($developer))->toBe(TeamRole::Viewer);
});

test('developers and viewers cannot manage members', function (): void {
    $owner = User::factory()->create();
    $developer = User::factory()->create();
    $viewer = User::factory()->create();
    $team = teamWith($owner, ['developer' => $developer, 'viewer' => $viewer]);

    $this->actingAs($developer)->patch(route('teams.members.update', [$team, $viewer]), ['role' => 'admin'])->assertForbidden();
    $this->actingAs($viewer)->delete(route('teams.members.destroy', [$team, $developer]))->assertForbidden();
});

test('a team keeps at least one owner', function (): void {
    $owner = User::factory()->create();
    $team = teamWith($owner);

    $this->actingAs($owner)->delete(route('teams.members.destroy', [$team, $owner]))->assertSessionHasErrors('member');

    expect($team->roleOf($owner))->toBe(TeamRole::Owner);
});

test('team pages are hidden from people outside the team', function (): void {
    $team = teamWith(User::factory()->create());

    $this->actingAs(User::factory()->create())->get(route('teams.show', $team))->assertNotFound();
});

test('team page lists members and pending invitations for admins', function (): void {
    $owner = User::factory()->create(['name' => 'Olive Owner']);
    $team = teamWith($owner, ['viewer' => User::factory()->create(['name' => 'Vic Viewer'])]);
    $team->invitations()->create([
        'email' => 'pending@example.com',
        'role' => TeamRole::Developer,
        'token_hash' => hash('sha256', 't'),
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($owner)->get(route('teams.show', $team))
        ->assertOk()
        ->assertSee('Olive Owner')
        ->assertSee('Vic Viewer')
        ->assertSee('pending@example.com');
});

test('deleting a team hands its sites back to their creators', function (): void {
    $owner = User::factory()->create();
    $creator = User::factory()->create();
    $team = teamWith($owner, ['developer' => $creator]);
    $site = Site::factory()->create(['user_id' => $creator->id, 'team_id' => $team->id]);

    $this->actingAs($owner)->delete(route('teams.destroy', $team))->assertRedirect(route('dashboard'));

    expect($team->fresh()->trashed())->toBeTrue()
        ->and($site->fresh()->team_id)->toBeNull()
        ->and($creator->can('view', $site->fresh()))->toBeTrue();
});

test('only owners can delete a team', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $team = teamWith($owner, ['admin' => $admin]);

    $this->actingAs($admin)->delete(route('teams.destroy', $team))->assertForbidden();
    expect($team->fresh()->trashed())->toBeFalse();
});

test('a site owner can move their site into a team and back', function (): void {
    $user = User::factory()->create();
    $team = teamWith($user);
    $site = Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->patch(route('sites.team.update', $site->slug), ['team_id' => $team->id])->assertRedirect();
    expect($site->fresh()->team_id)->toBe($team->id);

    $this->patch(route('sites.team.update', $site->slug), ['team_id' => ''])->assertRedirect();
    expect($site->fresh()->team_id)->toBeNull();
});

test('a site cannot be moved into a team you are not in', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $otherTeam = teamWith(User::factory()->create());

    $this->actingAs($user)->patch(route('sites.team.update', $site->slug), ['team_id' => $otherTeam->id])->assertNotFound();
    expect($site->fresh()->team_id)->toBeNull();
});

test('the header offers the team switcher', function (): void {
    $user = User::factory()->create();
    teamWith($user);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-team-switcher', false)
        ->assertSee('Acme web team');
});

test('site settings show the team card with the teams you can move the site into', function (): void {
    $user = User::factory()->create();
    teamWith($user);
    $site = Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('data-site-team-form', false)
        ->assertSee('Acme web team');
});

test('the members page lists people with their role menu, pending invites and what each role can do', function (): void {
    $owner = User::factory()->create(['name' => 'Olive Owner']);
    $dev = User::factory()->create(['name' => 'Dev Person', 'email' => 'dev@example.com']);
    $team = teamWith($owner, ['developer' => $dev]);
    $team->invitations()->create([
        'email' => 'new@example.com',
        'role' => TeamRole::Viewer,
        'token_hash' => hash('sha256', 'members-page-token'),
        'invited_by' => $owner->id,
        'expires_at' => now()->addDays(5),
    ]);

    $this->actingAs($owner)->get(route('teams.show', $team))
        ->assertOk()
        ->assertSee('Everyone in Acme web team can see its sites.')
        ->assertSee('data-lifna-open="invite-people"', false)
        ->assertSee('Actions for Dev Person')
        ->assertDontSee('Actions for Olive Owner')
        ->assertSee('id="member-role-' . $dev->id . '-admin"', false)
        ->assertSee('Remove from team…')
        ->assertSee('Waiting to join')
        ->assertSee('new@example.com')
        ->assertSee('Cancel invite')
        ->assertSee('What each role can do')
        ->assertSee(TeamRole::Viewer->description())
        ->assertDontSee('Delete team…');

    // Leaving and deleting moved to Team settings.
    $this->actingAs($owner)->get(route('teams.settings', $team))
        ->assertOk()
        ->assertSee('Delete team…')
        ->assertSee('name="name"', false);
});

test('a viewer sees members and roles but no invite or role controls', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $team = teamWith($owner, ['viewer' => $viewer]);

    $this->actingAs($viewer)->get(route('teams.show', $team))
        ->assertOk()
        ->assertSee('What each role can do')
        ->assertDontSee('data-lifna-open="invite-people"', false)
        ->assertDontSee('Remove from team…');

    $this->actingAs($viewer)->get(route('teams.settings', $team))
        ->assertOk()
        ->assertDontSee('Delete team…')
        ->assertDontSee('name="name"', false)
        ->assertSee('Leave team…');
});

test('team settings are only for members', function (): void {
    $owner = User::factory()->create();
    $team = teamWith($owner);

    $this->actingAs(User::factory()->create())->get(route('teams.settings', $team))->assertNotFound();
});
