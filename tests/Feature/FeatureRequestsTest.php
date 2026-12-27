<?php

use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\User;
use App\Notifications\FeatureRequestedNotification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/** @param list<array<string, mixed>> $extra */
function fakeBacklog(array $extra = []): void
{
    Http::fake(['api.github.com/repos/lifnaio/lifna-core/issues*' => Http::response([
        ['number' => 162, 'title' => 'Balance sites across servers', 'body' => "Spread **busy** sites <script>alert(1)</script>out.\n\nPlanned.\n\n---\n_Footer_"],
        ['number' => 161, 'title' => 'Move a site yourself', 'body' => null],
        ['number' => 160, 'title' => 'A pull request', 'body' => '', 'pull_request' => ['url' => 'https://api.github.com/x']],
        ...$extra,
    ])]);
}

function featureAdmin(): User
{
    Role::findOrCreate('admin');

    return User::factory()->create()->assignRole('admin');
}

test('guests are sent to sign in', function (): void {
    $this->get('/feature-requests')->assertRedirect('/login');
    $this->post('/feature-requests/161/vote')->assertRedirect('/login');
});

test('members see the open issues without pull requests, most votes first', function (): void {
    fakeBacklog();
    FeatureVote::create(['user_id' => User::factory()->create()->id, 'issue_number' => 162]);

    $this->actingAs(User::factory()->create())->get(route('feature-requests.index'))
        ->assertOk()
        ->assertSeeInOrder(['Balance sites across servers', 'Spread busy sites', 'Move a site yourself'])
        ->assertSee('https://github.com/lifnaio/lifna-core/issues/162', false)
        ->assertDontSee('A pull request')
        ->assertDontSee('<script>alert(1)', false)
        ->assertDontSee('Footer');
});

test('the page shows the release you are on', function (): void {
    fakeBacklog();
    config()->set('lifna.app_version', 'v1.4.0');
    config()->set('lifna.app_version_url', 'https://github.com/lifnaio/lifna-core/releases/tag/v1.4.0');

    $this->actingAs(User::factory()->create())->get(route('feature-requests.index'))
        ->assertSeeInOrder(['on Lifna', 'v1.4.0', 'What changed in this release']);

    config()->set('lifna.app_version');
    $this->get(route('feature-requests.index'))->assertOk()->assertSee('has no release number');
});

test('a member votes once for an issue and can take the vote back', function (): void {
    fakeBacklog();
    $user = User::factory()->create();
    $other = User::factory()->create();
    FeatureVote::create(['user_id' => $other->id, 'issue_number' => 161]);

    $this->actingAs($user)->post(route('feature-requests.vote', 161))->assertRedirect(route('feature-requests.index') . '#feature-161');
    $this->post(route('feature-requests.vote', 161));
    expect(FeatureVote::where('issue_number', 161)->count())->toBe(2);
    $this->get(route('feature-requests.index'))->assertSee('You voted for this')->assertSee('Move a site yourself, 2 votes');

    $this->delete(route('feature-requests.withdraw-vote', 161));
    expect(FeatureVote::pluck('user_id')->all())->toBe([$other->id]);
});

test('a vote for something that is not on the list is refused', function (int $issue): void {
    fakeBacklog();

    $this->actingAs(User::factory()->create())->post(route('feature-requests.vote', $issue))->assertNotFound();
    expect(FeatureVote::count())->toBe(0);
})->with(['a pull request' => 160, 'unknown' => 999]);

test('GitHub is asked once for many visits, and the last good list stays when it fails', function (): void {
    Http::fake(['api.github.com/*' => Http::sequence()->push([['number' => 161, 'title' => 'Move a site yourself', 'body' => '']])->pushStatus(403)]);
    $this->actingAs(User::factory()->create());

    $this->get(route('feature-requests.index'))->assertSee('Move a site yourself');
    $this->get(route('feature-requests.index'));
    Http::assertSentCount(1);

    $this->travel(6)->minutes();
    $this->get(route('feature-requests.index'))->assertOk()->assertSee('Move a site yourself');
    Http::assertSentCount(2);
});

test('a request can still be sent when the list has never loaded', function (): void {
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    $this->actingAs(User::factory()->create())->get(route('feature-requests.index'))->assertOk()
        ->assertSee('be loaded right now')->assertSee('Send request');
});

test('a request is private: the team is emailed and nothing is sent to GitHub', function (): void {
    fakeBacklog();
    Notification::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('feature-requests.store'), ['title' => 'Dark mode', 'details' => 'For acme.example at night'])
        ->assertRedirect(route('feature-requests.index'))->assertSessionHas('success');

    expect(FeatureRequest::sole())->user_id->toBe($user->id)->status->toBe('new');
    Notification::assertSentOnDemand(FeatureRequestedNotification::class);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');

    $this->get(route('feature-requests.index'))->assertSee('Dark mode')->assertSee('Waiting for Lifna');
    $this->actingAs(User::factory()->create())->get(route('feature-requests.index'))->assertDontSee('Dark mode');
});

test('a request needs a title and details', function (): void {
    $this->actingAs(User::factory()->create())->post(route('feature-requests.store'), ['title' => str_repeat('a', 121)])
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
    $this->actingAs($user)->get(route('feature-requests.index'))->assertSee('On the list')->assertSee('Good idea');
});

test('an issue written since the list was cached can be linked straight away', function (): void {
    $old = ['number' => 161, 'title' => 'Move a site yourself', 'body' => ''];
    Http::fake(['api.github.com/*' => Http::sequence()->push([$old])->push([$old, ['number' => 190, 'title' => 'Dark mode', 'body' => '']])]);
    $item = FeatureRequest::create(['user_id' => User::factory()->create()->id, 'title' => 'Dark mode', 'details' => 'Please']);

    $this->actingAs(featureAdmin())->get(route('feature-requests.index'))->assertDontSee('issues/190');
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
    $this->actingAs($user)->get(route('feature-requests.index'))->assertSee('Not planned')->assertSee('Nobody else has asked.');
});

test('votes and requests go when their account is deleted', function (string $table): void {
    // The test connection doesn't enforce foreign keys, so check the rule itself.
    $key = collect(Schema::getForeignKeys($table))->sole(fn (array $key): bool => $key['columns'] === ['user_id']);

    expect($key['on_delete'])->toBe('cascade');
})->with(['feature_votes', 'feature_requests']);

test('an install without a feedback repository has no feature requests page', function (): void {
    config()->set('lifna.feedback.repository', '');

    $this->actingAs(User::factory()->create())->get('/feature-requests')->assertNotFound();
    $this->get(route('dashboard'))->assertDontSee('Feature requests');
});

test('the build finds the release tag of the commit being built', function (bool $annotated): void {
    $dir = sys_get_temp_dir() . '/lifna-release-' . bin2hex(random_bytes(6));
    $git = 'git -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false -c tag.gpgsign=false';
    $script = base_path('scripts/release-version.sh');
    try {
        Process::run("git init -q {$dir} && cd {$dir} && {$git} commit -q --allow-empty -m one")->throw();
        $run = fn (): string => Process::path($dir)->env(['LIFNA_RELEASE_REPOSITORY' => $dir])->run(['bash', $script])->throw()->output();
        expect($run())->toBe('');

        Process::path($dir)->run("{$git} tag v1.9.0 && {$git} tag nightly && {$git} tag " . ($annotated ? '-a -m notes ' : '') . 'v1.10.0')->throw();
        expect($run())->toContain("LIFNA_APP_VERSION=v1.10.0\n")->toContain("/releases/tag/v1.10.0\n");

        Process::path($dir)->run("{$git} commit -q --allow-empty -m two")->throw();
        expect($run())->toBe('');
    } finally {
        Illuminate\Support\Facades\File::deleteDirectory($dir);
    }
})->with(['plain tag' => false, 'annotated tag' => true]);
