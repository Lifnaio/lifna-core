<?php

use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\User;
use App\Notifications\FeatureRequestedNotification;
use App\Services\Feedback\BuildCommit;
use App\Services\GitHubAppService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/** @param list<array<string, mixed>> $extra */
function fakeBacklog(array $extra = []): void
{
    config()->set('lifna.app_commit', str_repeat('a', 40));
    Http::fake([
        'api.github.com/repos/lifnaio/lifna-core/issues*' => Http::response([
            ['number' => 162, 'title' => 'Balance sites across servers', 'body' => '## Why

Spread **busy** sites <script>alert(1)</script>out.

Planned.

---
_Footer_'],
            ['number' => 161, 'title' => 'Move a site yourself', 'body' => null],
            ['number' => 160, 'title' => 'A pull request', 'body' => '', 'pull_request' => ['url' => 'https://api.github.com/x']],
            ...$extra,
        ]),
        'api.github.com/repos/lifnaio/lifna-core/tags*' => Http::response([
            ['name' => 'v1.1.0', 'commit' => ['sha' => str_repeat('b', 40)]],
            ['name' => 'v1.0.0', 'commit' => ['sha' => str_repeat('a', 40)]],
        ]),
        'api.github.com/repos/lifnaio/lifna-core/releases*' => Http::response([
            ['tag_name' => 'v1.2.0', 'body' => 'Not out yet', 'published_at' => null, 'draft' => true],
            ['tag_name' => 'v1.1.0', 'body' => 'Newer things', 'published_at' => '2026-12-27T09:00:00Z'],
            ['tag_name' => 'v1.0.0', 'body' => '- Votes <script>alert(1)</script>
- [bad](javascript:alert(1))', 'published_at' => '2026-12-26T09:00:00Z'],
        ]),
    ]);
}

function featureAdmin(): User
{
    Role::findOrCreate('admin');

    return User::factory()->create()->assignRole('admin');
}

test('guests are sent to sign in', function (): void {
    $this->get('/whats-new')->assertRedirect('/login');
    $this->post('/whats-new/features/161/vote')->assertRedirect('/login');
});

test('members see the open issues without pull requests, most votes first', function (): void {
    fakeBacklog();
    FeatureVote::create(['user_id' => User::factory()->create()->id, 'issue_number' => 162]);

    $this->actingAs(User::factory()->create())->get(route('whats-new'))
        ->assertOk()
        ->assertSeeInOrder(['Balance sites across servers', 'Spread busy sites', 'Move a site yourself'])
        ->assertSee('https://github.com/lifnaio/lifna-core/issues/162', false)
        ->assertDontSee('A pull request')
        ->assertDontSee('<script>alert(1)', false)
        ->assertDontSee('Footer');
});

test('the release in use is the one made from the commit Lifna was built from, not the newest', function (): void {
    fakeBacklog();

    $page = $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertOk()
        ->assertSeeInOrder(['You are using Lifna', 'v1.0.0', 'Released 26 December 2026'])
        ->assertSeeInOrder(['data-release="v1.1.0"', 'data-release="v1.0.0"', 'In use'], false)
        ->assertDontSee('v1.2.0')
        ->assertDontSee('javascript:alert', false);

    expect(substr_count((string) $page->getContent(), 'In use'))->toBe(1);
});

test('a version the deploy wrote down wins over the commit', function (): void {
    fakeBacklog();
    config()->set('lifna.app_version', 'v1.1.0');

    $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertSeeInOrder(['You are using Lifna', 'v1.1.0', 'Released 27 December 2026']);
});

test('a build from any other commit says it is not a numbered release', function (): void {
    fakeBacklog();
    config()->set('lifna.app_commit', str_repeat('c', 40));

    $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertSee("isn't a numbered release", false)->assertSee('ccccccc')->assertDontSee('In use');
});

test('the menu links to the page and names the release without asking GitHub', function (): void {
    fakeBacklog();
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))->assertOk()->assertSee("What's new", false)->assertSee('lucide:megaphone', false)->assertDontSee('Lifna v1.0.0');
    Http::assertNothingSent();

    $this->get(route('whats-new'));
    $this->get(route('dashboard'))->assertSee('Lifna v1.0.0');
});

test('the old address still works', function (): void {
    $this->actingAs(User::factory()->create())->get('/feature-requests')->assertRedirect('/whats-new');
});

test('the build commit is read from an archive, a detached checkout or a branch', function (): void {
    $root = storage_path('framework/testing/build-commit-' . bin2hex(random_bytes(4)));
    File::ensureDirectoryExists("{$root}/.git/refs/heads");
    try {
        expect(BuildCommit::read($root))->toBeNull();

        File::put("{$root}/release-commit.txt", '$Format:%H$');
        File::put("{$root}/.git/HEAD", "ref: refs/heads/main\n");
        File::put("{$root}/.git/packed-refs", str_repeat('d', 40) . " refs/heads/main\n");
        expect(BuildCommit::read($root))->toBe(str_repeat('d', 40));

        File::put("{$root}/.git/refs/heads/main", str_repeat('e', 40) . "\n");
        expect(BuildCommit::read($root))->toBe(str_repeat('e', 40));

        File::put("{$root}/.git/HEAD", str_repeat('f', 40) . "\n");
        expect(BuildCommit::read($root))->toBe(str_repeat('f', 40));

        File::put("{$root}/release-commit.txt", str_repeat('a', 40) . "\n");
        expect(BuildCommit::read($root))->toBe(str_repeat('a', 40));
    } finally {
        File::deleteDirectory($root);
    }
});

test('a member votes once for an issue and can take the vote back', function (): void {
    fakeBacklog();
    $user = User::factory()->create();
    $other = User::factory()->create();
    FeatureVote::create(['user_id' => $other->id, 'issue_number' => 161]);

    $this->actingAs($user)->post(route('whats-new.vote', 161))->assertRedirect(route('whats-new') . '#feature-161');
    $this->post(route('whats-new.vote', 161));
    expect(FeatureVote::where('issue_number', 161)->count())->toBe(2);
    $this->get(route('whats-new'))->assertSee('aria-pressed="true"', false)->assertSee('Move a site yourself, 2 votes');

    $this->delete(route('whats-new.vote.destroy', 161));
    expect(FeatureVote::pluck('user_id')->all())->toBe([$other->id]);
});

test('a vote for something that is not on the list is refused', function (int $issue): void {
    fakeBacklog();

    $this->actingAs(User::factory()->create())->post(route('whats-new.vote', $issue))->assertRedirect(route('whats-new'))->assertSessionHas('error');
    expect(FeatureVote::count())->toBe(0);
})->with(['a pull request' => 160, 'unknown' => 999]);

test('GitHub is asked once for many visits, and the last good list stays when it fails', function (): void {
    $up = true;
    Http::fake(function (Request $request) use (&$up) {
        return $up ? Http::response(str_contains($request->url(), '/issues') ? [['number' => 161, 'title' => 'Move a site yourself', 'body' => '']] : []) : Http::response('down', 500);
    });
    $this->actingAs(User::factory()->create());

    $this->get(route('whats-new'))->assertSee('Move a site yourself');
    $this->get(route('whats-new'));
    Http::assertSentCount(3);

    $up = false;
    $this->travel(11)->minutes();
    $this->get(route('whats-new'))->assertOk()->assertSee('Move a site yourself');
});

test('the list loads without credentials when GitHub refuses the ones Lifna has', function (): void {
    config()->set('lifna.github.client_id', 'old');
    config()->set('lifna.github.client_secret', 'expired');
    Http::fake(fn (Request $request) => $request->hasHeader('Authorization')
        ? Http::response(['message' => 'Bad credentials'], 401)
        : Http::response(str_contains($request->url(), '/issues') ? [['number' => 161, 'title' => 'Move a site yourself', 'body' => '']] : []));

    $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertOk()->assertSee('Move a site yourself');
});

test('the list is read as the GitHub App when it is installed on the repository', function (): void {
    fakeBacklog();
    $this->partialMock(GitHubAppService::class, function ($mock): void {
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('installationIdFor')->with('lifnaio/lifna-core')->andReturn(77);
        $mock->shouldReceive('repositoryToken')->with(77, 'lifnaio/lifna-core', true)->andReturn('token-77');
    });

    $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertSee('Move a site yourself');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-77'));
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
});

test('when GitHub has never answered the page says so, and tries again after a minute', function (): void {
    config()->set('lifna.app_commit', str_repeat('a', 40));
    $up = false;
    Http::fake(function (Request $request) use (&$up) {
        return $up ? Http::response(str_contains($request->url(), '/issues') ? [['number' => 161, 'title' => 'Move a site yourself', 'body' => '']] : []) : Http::response('down', 500);
    });
    $this->actingAs(User::factory()->create());

    $this->get(route('whats-new'))->assertOk()->assertSee("The list couldn't be loaded")->assertSee('Request a feature')
        ->assertDontSee("isn't a numbered release", false);

    $up = true;
    $this->travel(61)->seconds();
    $this->get(route('whats-new'))->assertSee('Move a site yourself');
});

test('a request is private: the team is emailed and nothing is sent to GitHub', function (): void {
    fakeBacklog();
    Notification::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('whats-new.request.store'), ['title' => 'Dark mode', 'details' => 'For acme.example at night'])
        ->assertRedirect(route('whats-new'))->assertSessionHas('success');

    expect(FeatureRequest::sole())->user_id->toBe($user->id)->status->toBe('new');
    Notification::assertSentOnDemand(FeatureRequestedNotification::class);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');

    $this->get(route('whats-new'))->assertSee('Dark mode')->assertSee('Waiting for review');
    $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertDontSee('Dark mode');
});

test('a request needs a title and details', function (): void {
    $this->actingAs(User::factory()->create())->post(route('whats-new.request.store'), ['title' => str_repeat('a', 121)])
        ->assertSessionHasErrors(['title', 'details']);
});

test('only admins can review requests', function (): void {
    $user = User::factory()->create();
    $item = FeatureRequest::create(['user_id' => $user->id, 'title' => 'Dark mode', 'details' => 'Please']);

    $this->actingAs($user)->get(route('admin.feature-requests.index'))->assertForbidden();
    $this->post(route('admin.feature-requests.review', $item), ['decision' => 'decline'])->assertForbidden();
    expect($item->fresh()->status)->toBe('new');
});

test('an admin links a request to an issue, which counts the member\'s vote', function (): void {
    fakeBacklog();
    $user = User::factory()->create();
    $item = FeatureRequest::create(['user_id' => $user->id, 'title' => 'Dark mode', 'details' => 'Please']);

    $this->actingAs(featureAdmin())->get(route('admin.feature-requests.index'))->assertOk()
        ->assertSee('Please')->assertSee('1 feature request to review')
        ->assertSee('https://github.com/lifnaio/lifna-core/issues/new?labels=enhancement', false);
    $this->post(route('admin.feature-requests.review', $item), ['decision' => 'list', 'issue_number' => 161, 'reply' => 'Good idea'])
        ->assertSessionHasNoErrors();

    expect($item->fresh())->status->toBe('listed')->issue_number->toBe(161)
        ->and(FeatureVote::where(['user_id' => $user->id, 'issue_number' => 161])->exists())->toBeTrue();
    $this->actingAs($user)->get(route('whats-new'))->assertSee('Added')->assertSee('Good idea');
});

test('an issue written since the list was cached can be linked straight away', function (): void {
    $old = ['number' => 161, 'title' => 'Move a site yourself', 'body' => ''];
    Http::fake([
        'api.github.com/*/issues*' => Http::sequence()->push([$old])->push([$old, ['number' => 190, 'title' => 'Dark mode', 'body' => '']]),
        'api.github.com/*' => Http::response([]),
    ]);
    $item = FeatureRequest::create(['user_id' => User::factory()->create()->id, 'title' => 'Dark mode', 'details' => 'Please']);

    $this->actingAs(featureAdmin())->get(route('whats-new'))->assertDontSee('issues/190');
    $this->post(route('admin.feature-requests.review', $item), ['decision' => 'list', 'issue_number' => 190])->assertSessionHasNoErrors();
    expect($item->fresh()->issue_number)->toBe(190);
});

test('a request cannot be linked to an issue that is not on the list', function (): void {
    fakeBacklog();
    $item = FeatureRequest::create(['user_id' => User::factory()->create()->id, 'title' => 'Dark mode', 'details' => 'Please']);
    $this->actingAs(featureAdmin());

    $this->post(route('admin.feature-requests.review', $item), ['decision' => 'list', 'issue_number' => 999])->assertSessionHasErrors('issue_number');
    $this->post(route('admin.feature-requests.review', $item), ['decision' => 'list'])->assertSessionHasErrors('issue_number');
    expect($item->fresh()->status)->toBe('new');
});

test('an admin can turn a request down with a reply', function (): void {
    fakeBacklog();
    $user = User::factory()->create();
    $item = FeatureRequest::create(['user_id' => $user->id, 'title' => 'Fax support', 'details' => 'Please']);

    $this->actingAs(featureAdmin())->post(route('admin.feature-requests.review', $item), ['decision' => 'decline', 'reply' => 'Nobody else has asked.']);
    $this->actingAs($user)->get(route('whats-new'))->assertSee('Not planned')->assertSee('Nobody else has asked.');
});

test('votes and requests go when their account is deleted', function (string $table): void {
    // The test connection doesn't enforce foreign keys, so check the rule itself.
    $key = collect(Schema::getForeignKeys($table))->sole(fn (array $key): bool => $key['columns'] === ['user_id']);

    expect($key['on_delete'])->toBe('cascade');
})->with(['feature_votes', 'feature_requests']);

test('an install without a feedback repository shows the version alone and never asks GitHub', function (): void {
    config()->set('lifna.feedback.repository', '');
    config()->set('lifna.app_version', 'v1.0.0');
    Http::fake();

    $this->actingAs(User::factory()->create())->get(route('whats-new'))->assertOk()->assertSee('v1.0.0')
        ->assertDontSee('Request a feature')->assertDontSee('Vote on features');
    $this->get(route('whats-new.request'))->assertNotFound();
    $this->post(route('whats-new.request.store'), ['title' => 'A', 'details' => 'B'])->assertNotFound();
    $this->post(route('whats-new.vote', 161))->assertNotFound();
    Http::assertNothingSent();
});
