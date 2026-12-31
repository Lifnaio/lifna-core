<?php

declare(strict_types=1);

use App\Models\ConsentRecord;
use App\Models\User;
use App\Notifications\TermsUpdatedNotification;
use App\Services\EmailSignupService;
use App\Services\Legal\ServiceCommitments;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    foreach (['customer', 'admin'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
    config()->set('lifna.legal.terms_version', '2030-03-01');
    config()->set('lifna.legal.terms_notice_days', 30);
    $this->travelTo('2030-03-10 12:00:00');
    $this->agreeing = ['terms_accepted' => '1', 'version' => '2030-03-01'];
});

function customerOnEarlierTerms(): User
{
    return User::factory()->create(['terms_version' => null, 'terms_accepted_at' => now()->subYear()]);
}

test('signing up records the version the person agreed to and when', function (): void {
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    $link = URL::temporarySignedRoute('register.complete', now()->addHour(), ['email' => 'jane@example.com', 'name' => 'Jane', 'terms' => '2030-02-01']);

    $this->post($link, ['name' => 'Jane', 'account_for' => 'individual', 'password' => 'Correct-Horse-9-Battery', 'password_confirmation' => 'Correct-Horse-9-Battery']);

    $user = User::where('email', 'jane@example.com')->firstOrFail();
    expect($user->terms_version)->toBe('2030-02-01')
        ->and($user->terms_accepted_at?->toDateString())->toBe('2030-03-10')
        ->and($user->consentRecords()->pluck('version', 'type')->all())->toBe([
            'terms' => '2030-02-01',
            'privacy' => config('lifna.legal.privacy_version'),
            'dpa' => config('lifna.legal.dpa_version'),
        ]);
});

test('the sign-up email carries the version that was on show', function (): void {
    Notification::fake();
    app(EmailSignupService::class)->sendLink('Jane', 'jane@example.com');

    Notification::assertSentOnDemand(App\Notifications\EmailSignupLinkNotification::class, fn ($notification): bool => str_contains((string) $notification->toMail(new stdClass)->actionUrl, 'terms=2030-03-01'));
});

test('an account created without the sign-up form agrees before anything else', function (): void {
    $user = User::factory()->create(['terms_version' => null, 'terms_accepted_at' => null]);

    $this->actingAs($user)->get(route('sites.create'))->assertRedirect(route('terms.review'));
    $this->get(route('sites.index'))->assertRedirect(route('terms.review'));
    $this->getJson(route('sites.index'))->assertForbidden();
    $this->get(route('terms.review'))->assertOk()->assertSee('Agree to the terms')->assertSee('Service levels');

    $this->post(route('terms.accept'), $this->agreeing)->assertRedirect(route('sites.index'));
    expect($user->fresh()->terms_version)->toBe('2030-03-01');
    $this->get(route('sites.create'))->assertOk();
});

test('agreeing needs the tick and the version now in force', function (): void {
    $user = customerOnEarlierTerms();
    $this->actingAs($user)->post(route('terms.accept'), ['version' => '2030-03-01'])->assertSessionHasErrors('terms_accepted');
    $this->post(route('terms.accept'), ['terms_accepted' => '1', 'version' => '2030-02-01'])->assertSessionHasErrors('version');

    expect($user->fresh()->terms_version)->toBeNull()->and(ConsentRecord::count())->toBe(0);
});

test('an existing customer is asked during the notice period without being stopped', function (): void {
    Notification::fake();
    $this->actingAs(customerOnEarlierTerms())->get(route('sites.create'))->assertOk()->assertSee('Please read and agree to them.');

    $this->artisan('lifna:terms-notice --send');
    $this->get(route('sites.create'))->assertOk()->assertSee('Please agree by 9 Apr 2030.');
    $this->get(route('terms.review'))->assertOk()->assertSee('Please agree by 9 Apr 2030.');

    $this->post(route('terms.accept'), $this->agreeing);
    $this->get(route('sites.create'))->assertOk()->assertDontSee('data-terms-prompt', false);
});

test('buying a server needs the current terms even during the notice period', function (): void {
    config()->set('lifna.pod.enabled', true);
    $this->actingAs(customerOnEarlierTerms())->get(route('servers.create'))->assertRedirect(route('terms.review'));
    $this->post(route('servers.store'))->assertRedirect(route('terms.review'));
});

test('after the notice period changes wait, but leaving never does', function (): void {
    Notification::fake();
    $this->actingAs(customerOnEarlierTerms());
    $this->artisan('lifna:terms-notice --send');
    $this->travelTo('2030-04-09 12:00:00');
    $this->get(route('sites.create'))->assertOk();
    $this->travelTo('2030-04-10 12:00:00');

    $this->get(route('sites.create'))->assertRedirect(route('terms.review'));
    foreach (['sites.index', 'account.show', 'support.create'] as $page) {
        $this->get(route($page))->assertOk();
    }
    foreach (['exports.create', 'backups.download', 'sites.destroy', 'servers.destroy', 'workspace.subscription.cancel.store', 'account.delete'] as $name) {
        expect(Illuminate\Support\Facades\Route::has($name))->toBeTrue();
    }
});

test('a customer who was never emailed is asked but not stopped, and gets the full notice when they are', function (): void {
    Notification::fake();
    $user = customerOnEarlierTerms();
    $this->travelTo('2030-08-01 12:00:00');
    $this->actingAs($user)->get(route('sites.create'))->assertOk()->assertSee('data-terms-prompt', false);

    $this->artisan('lifna:terms-notice --send')->expectsOutputToContain('until 2030-08-31');
    Notification::assertSentTo($user, TermsUpdatedNotification::class, fn ($notice): bool => $notice->deadline->toDateString() === '2030-08-31');
    $this->travelTo('2030-08-31 12:00:00');
    $this->get(route('sites.create'))->assertOk();
});

test('administrators are not asked', function (): void {
    $admin = User::factory()->create(['terms_version' => null]);
    $admin->assignRole('admin');
    $this->travelTo('2030-06-01');

    $this->actingAs($admin)->get(route('admin.users'))->assertOk()->assertDontSee('data-terms-prompt', false);
});

test('the notice goes once to each customer who has not agreed, and only with --send', function (): void {
    Notification::fake();
    $waiting = customerOnEarlierTerms();
    $agreed = User::factory()->create(['terms_version' => '2030-03-01']);

    $this->artisan('lifna:terms-notice')->expectsOutputToContain('1 customer(s) would be emailed')->assertSuccessful();
    Notification::assertNothingSent();

    $this->artisan('lifna:terms-notice --send')->assertSuccessful();
    $this->artisan('lifna:terms-notice --send')->expectsOutputToContain('Emailed 0')->assertSuccessful();
    Notification::assertSentToTimes($waiting, TermsUpdatedNotification::class, 1);
    Notification::assertNotSentTo($agreed, TermsUpdatedNotification::class);
    expect($waiting->fresh()->terms_version)->toBeNull();
});

test('the page and the terms give the same responsibilities and service levels', function (): void {
    $commitments = app(ServiceCommitments::class);
    foreach (['marketing.responsibilities', 'terms'] as $name) {
        $page = $this->get(route($name))->assertOk();
        foreach ($commitments->responsibilities() as $row) {
            $page->assertSee($row['lifna'])->assertSee($row['you']);
        }
        foreach ($commitments->serviceLevels() as $level) {
            $page->assertSee($level['promise']);
        }
        foreach (['99.9', '24/7', 'on call', 'around the clock', 'looks after', 'managed'] as $phrase) {
            $page->assertDontSee($phrase);
        }
    }
    $this->get(route('sitemap'))->assertSee('/what-we-do-and-what-you-do');
});
