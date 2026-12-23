<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteSendingDomain;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    config()->set('lifna.resend.api_key', 're_lifna_full_access');
    config()->set('lifna.resend.base_url', 'https://api.resend.test');
    config()->set('lifna.platform_smtp.from_address', 'noreply@lifna.io');
    Cache::flush();
    Http::preventStrayRequests();

    $this->provisioner = new class extends MockSiteProvisioningService
    {
        public array $restarted = [];

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->restarted[] = $env->slug;

            return true;
        }
    };
    app()->instance(SiteProvisioningService::class, $this->provisioner);
});

function emailCustomer(): User
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    return $user;
}

function relaySite(User $user, array $attributes = []): Site
{
    $site = Site::factory()->for($user)->create([
        'slug' => 'kestrel',
        'name' => 'Kestrel Ceramics',
        'billing_status' => 'active',
        'email_sending_enabled' => true,
        'email_use_platform_relay' => true,
        ...$attributes,
    ]);
    Environment::factory()->for($site)->create(['slug' => 'main', 'server_path' => 'kestrel-main-data']);

    return $site;
}

function resendDomainResponse(string $status, string $recordStatus): array
{
    return [
        'id' => 'dom_123',
        'name' => 'notifications.kestrel.test',
        'status' => $status,
        'region' => 'eu-west-1',
        'records' => [
            ['record' => 'SPF', 'name' => 'send.notifications', 'type' => 'MX', 'value' => 'feedback-smtp.eu-west-1.amazonses.com', 'priority' => 10, 'ttl' => 'Auto', 'status' => $recordStatus],
            ['record' => 'SPF', 'name' => 'send.notifications', 'type' => 'TXT', 'value' => '"v=spf1 include:amazonses.com ~all"', 'ttl' => 'Auto', 'status' => $recordStatus],
            ['record' => 'DKIM', 'name' => 'resend._domainkey.notifications', 'type' => 'TXT', 'value' => 'p=MIGfMA0GCSqGSIb3DQEB', 'ttl' => 'Auto', 'status' => $recordStatus],
        ],
    ];
}

test('adding a sending domain registers it with Resend in the chosen region and selects it', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    Http::fake([
        'https://api.resend.test/domains' => Http::response(resendDomainResponse('not_started', 'not_started'), 201),
    ]);

    $this->actingAs($user)
        ->post(route('sites.email.domains.store', $site->slug), ['domain' => ' Notifications.Kestrel.test ', 'region' => 'us-east-1'])
        ->assertRedirect()
        ->assertSessionHas('success');

    $domain = $site->sendingDomains()->firstOrFail();
    expect($domain->domain)->toBe('notifications.kestrel.test')
        ->and($domain->resend_domain_id)->toBe('dom_123')
        ->and($domain->status)->toBe('not_started')
        ->and($domain->statusLabel())->toBe('Not verified')
        ->and($domain->records())->toHaveCount(3)
        ->and($site->fresh()->sending_domain_id)->toBe($domain->id);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.resend.test/domains'
        && $request['name'] === 'notifications.kestrel.test'
        && $request['region'] === 'us-east-1');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET');
});

test('a sending domain must be a real domain that nobody else, including Lifna, sends from', function (string $domain): void {
    $user = emailCustomer();
    $site = relaySite($user);
    SiteSendingDomain::factory()->create(['domain' => 'taken.example.com']);
    Http::fake();

    $this->actingAs($user)
        ->post(route('sites.email.domains.store', $site->slug), ['domain' => $domain, 'region' => 'eu-west-1'])
        ->assertSessionHasErrorsIn('sendingDomain', ['domain']);

    expect($site->sendingDomains()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'lifna itself' => ['lifna.io'],
    'a lifna subdomain' => ['mail.lifna.io'],
    'another site\'s domain' => ['taken.example.com'],
    'an email address' => ['hello@example.com'],
    'a url' => ['https://example.com'],
]);

test('only people who can update the site can manage its sending domains', function (): void {
    $site = relaySite(emailCustomer());
    $domain = SiteSendingDomain::factory()->for($site)->create();
    $stranger = emailCustomer();
    Http::fake();

    $this->actingAs($stranger)
        ->post(route('sites.email.domains.store', $site->slug), ['domain' => 'notifications.evil.test', 'region' => 'eu-west-1'])
        ->assertForbidden();
    $this->actingAs($stranger)
        ->post(route('sites.email.domains.verify', [$site->slug, $domain->id]))
        ->assertForbidden();
    $this->actingAs($stranger)
        ->delete(route('sites.email.domains.destroy', [$site->slug, $domain->id]))
        ->assertForbidden();

    Http::assertNothingSent();
});

test('a site cannot verify or remove another site\'s sending domain', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    $other = SiteSendingDomain::factory()->create();
    Http::fake();

    $this->actingAs($user)
        ->post(route('sites.email.domains.verify', [$site->slug, $other->id]))
        ->assertNotFound();
    $this->actingAs($user)
        ->delete(route('sites.email.domains.destroy', [$site->slug, $other->id]))
        ->assertNotFound();
});

test('verifying records asks Resend to check, then gives the site a key limited to its domain', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, [
        'relay_from_address' => 'hello@notifications.kestrel.test',
        'resend_api_key_id' => 'key_platform',
        'resend_api_key' => 're_platform_limited',
        'resend_api_key_domain_id' => 'dom_lifna',
    ]);
    $domain = SiteSendingDomain::factory()->for($site)->create([
        'domain' => 'notifications.kestrel.test',
        'resend_domain_id' => 'dom_123',
        'status' => 'not_started',
    ]);
    $site->update(['sending_domain_id' => $domain->id]);
    Http::fake([
        'https://api.resend.test/domains/dom_123/verify' => Http::response(['object' => 'domain', 'id' => 'dom_123']),
        'https://api.resend.test/domains/dom_123' => Http::response(resendDomainResponse('verified', 'verified')),
        'https://api.resend.test/api-keys/key_platform' => Http::response([], 200),
        'https://api.resend.test/api-keys' => Http::response(['id' => 'key_site', 'token' => 're_site_limited'], 201),
    ]);

    $this->actingAs($user)
        ->post(route('sites.email.domains.verify', [$site->slug, $domain->id]))
        ->assertRedirect()
        ->assertSessionHas('success', 'notifications.kestrel.test is verified.');

    $site->refresh();
    expect($domain->fresh())
        ->status->toBe('verified')
        ->verified_at->not->toBeNull()
        ->check_error->toBeNull()
        ->and($site->resend_api_key_id)->toBe('key_site')
        ->and($site->resend_api_key_domain_id)->toBe('dom_123')
        ->and($site->getResendApiKeyDecrypted())->toBe('re_site_limited')
        ->and($site->getAttributes()['resend_api_key'])->not->toContain('re_site_limited')
        ->and($site->relayFromAddress())->toBe('hello@notifications.kestrel.test')
        ->and($this->provisioner->restarted)->toBe(['main']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.resend.test/domains/dom_123/verify'
        && $request->body() === '{}');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.resend.test/api-keys'
        && $request['permission'] === 'sending_access'
        && $request['domain_id'] === 'dom_123'
        && $request['name'] === 'lifna-kestrel');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.resend.test/api-keys/key_platform');
});

test('a failed check names the records that did not pass', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    $domain = SiteSendingDomain::factory()->for($site)->create(['domain' => 'notifications.kestrel.test', 'resend_domain_id' => 'dom_123']);
    $site->update(['sending_domain_id' => $domain->id]);
    Http::fake([
        'https://api.resend.test/domains/dom_123/verify' => Http::response(['object' => 'domain', 'id' => 'dom_123']),
        'https://api.resend.test/domains/dom_123' => Http::response(resendDomainResponse('failed', 'failed')),
    ]);

    $this->actingAs($user)
        ->post(route('sites.email.domains.verify', [$site->slug, $domain->id]))
        ->assertSessionHas('error');

    expect($domain->fresh()->statusLabel())->toBe('Failed')
        ->and($domain->fresh()->failingRecords())->toHaveCount(3)
        ->and($this->provisioner->restarted)->toBe([]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSeeInOrder(['3 records', "didn't pass"], false);
});

test('saving the sender builds the address on the chosen domain and mints a Lifna-only key until it verifies', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    $domain = SiteSendingDomain::factory()->for($site)->create(['domain' => 'notifications.kestrel.test', 'status' => 'pending']);
    Http::fake([
        'https://api.resend.test/domains?limit=100' => Http::response(['data' => [['id' => 'dom_lifna', 'name' => 'lifna.io']]]),
        'https://api.resend.test/api-keys' => Http::response(['id' => 'key_platform', 'token' => 're_platform_limited'], 201),
    ]);

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), [
        'email_sending_enabled' => '1',
        'mode' => 'platform',
        'sending_domain_id' => $domain->id,
        'relay_from_local' => 'Orders',
        'relay_from_name' => 'Kestrel orders',
    ])->assertRedirect()->assertSessionHas('warning');

    $site->refresh();
    expect($site->relay_from_address)->toBe('orders@notifications.kestrel.test')
        ->and($site->relay_from_name)->toBe('Kestrel orders')
        ->and($site->sending_domain_id)->toBe($domain->id)
        ->and($site->relayFromAddress())->toBe('noreply@lifna.io')
        ->and($site->resend_api_key_domain_id)->toBe('dom_lifna')
        ->and($this->provisioner->restarted)->toBe(['main']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.resend.test/api-keys'
        && $request['domain_id'] === 'dom_lifna'
        && $request['permission'] === 'sending_access');
});

test('the sender address must be a plain local part', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    $domain = SiteSendingDomain::factory()->verified()->for($site)->create();

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), [
        'email_sending_enabled' => '1',
        'mode' => 'platform',
        'sending_domain_id' => $domain->id,
        'relay_from_local' => 'me@elsewhere.test',
    ])->assertSessionHasErrors(['relay_from_local']);
});

test('a site cannot pick another site\'s sending domain', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    $other = SiteSendingDomain::factory()->verified()->create();

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), [
        'email_sending_enabled' => '1',
        'mode' => 'platform',
        'sending_domain_id' => $other->id,
        'relay_from_local' => 'hello',
    ])->assertSessionHasErrors(['sending_domain_id']);
});

test('turning email off or switching to custom SMTP revokes the site\'s key', function (array $input): void {
    $user = emailCustomer();
    $site = relaySite($user, [
        'resend_api_key_id' => 'key_site',
        'resend_api_key' => 're_site_limited',
        'resend_api_key_domain_id' => 'dom_123',
    ]);
    Http::fake(['https://api.resend.test/api-keys/key_site' => Http::response([], 200)]);

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), $input)->assertRedirect();

    expect($site->fresh())
        ->resend_api_key_id->toBeNull()
        ->resend_api_key->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.resend.test/api-keys/key_site');
})->with([
    'email off' => [['mode' => 'platform']],
    'custom smtp' => [['email_sending_enabled' => '1', 'mode' => 'custom', 'smtp_host' => 'smtp.example.com', 'smtp_port' => 587]],
]);

test('removing the sending domain deletes it from Resend and falls back to the Lifna sender', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, ['relay_from_address' => 'hello@notifications.kestrel.test']);
    $domain = SiteSendingDomain::factory()->verified()->for($site)->create([
        'domain' => 'notifications.kestrel.test',
        'resend_domain_id' => 'dom_123',
    ]);
    $site->update(['sending_domain_id' => $domain->id]);
    Http::fake([
        'https://api.resend.test/domains/dom_123' => Http::response(['object' => 'domain', 'id' => 'dom_123', 'deleted' => true]),
        'https://api.resend.test/domains?limit=100' => Http::response(['data' => [['id' => 'dom_lifna', 'name' => 'lifna.io']]]),
        'https://api.resend.test/api-keys' => Http::response(['id' => 'key_platform', 'token' => 're_platform_limited'], 201),
    ]);

    $this->actingAs($user)
        ->delete(route('sites.email.domains.destroy', [$site->slug, $domain->id]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $site->refresh();
    expect(SiteSendingDomain::find($domain->id))->toBeNull()
        ->and($site->sending_domain_id)->toBeNull()
        ->and($site->relay_from_address)->toBeNull()
        ->and($site->relayFromAddress())->toBe('noreply@lifna.io')
        ->and($site->resend_api_key_domain_id)->toBe('dom_lifna')
        ->and($this->provisioner->restarted)->toBe(['main']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.resend.test/domains/dom_123');
});

test('the email card shows each record with copy buttons, the status and who Drupal sends as', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, ['relay_from_address' => 'hello@notifications.kestrel.test', 'relay_from_name' => 'Kestrel']);
    $domain = SiteSendingDomain::factory()->for($site)->create([
        'domain' => 'notifications.kestrel.test',
        'status' => 'pending',
        'dns_records' => resendDomainResponse('pending', 'pending')['records'],
        'last_checked_at' => now()->subMinutes(3),
    ]);
    $site->update(['sending_domain_id' => $domain->id]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSeeInOrder(['Outgoing email', 'Sending as Kestrel &lt;noreply@lifna.io&gt;', 'Sending domain', 'notifications.kestrel.test', 'Verifying', 'Verify records'], false)
        ->assertSee('EU West (Ireland)')
        ->assertSee('Checked 3 minutes ago')
        ->assertSee('send.notifications')
        ->assertSee('feedback-smtp.eu-west-1.amazonses.com')
        ->assertSee('resend._domainkey.notifications')
        ->assertSee('data-copy-value="p=MIGfMA0GCSqGSIb3DQEB"', false)
        ->assertSee('_dmarc.notifications.kestrel.test')
        ->assertSee('@notifications.kestrel.test')
        ->assertSee('Kestrel &lt;noreply@lifna.io&gt;', false)
        ->assertSee('Drupal keeps sending from noreply@lifna.io until notifications.kestrel.test is verified.')
        ->assertSee('Created for this site when you save')
        ->assertDontSee('re_lifna_full_access');
});

test('the email card suggests a notifications subdomain when there is no sending domain yet', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, ['custom_domain' => 'www.kestrelceramics.example']);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('placeholder="notifications.kestrelceramics.example"', false)
        ->assertSee('Add a sending domain to send as your own address.')
        ->assertSee('US East (N. Virginia)');
});

test('the email card leads with one plain line saying how the site sends', function (array $attributes, string $line): void {
    $user = emailCustomer();
    $site = relaySite($user, ['slug' => 'acme', 'name' => 'Acme', ...$attributes]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSeeInOrder(['data-email-status', $line], false);
})->with([
    'off' => [['email_sending_enabled' => false], 'Email is off'],
    'lifna sender' => [[], 'Sending as Acme &lt;noreply@lifna.io&gt;'],
    'own smtp' => [['email_use_platform_relay' => false, 'smtp_host' => 'smtp.acme.example'], 'Sending through your own SMTP server'],
]);

test('a domain another account already holds offers a one-click switch to a notifications subdomain', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, ['slug' => 'acme', 'name' => 'Acme']);
    $taken = SiteSendingDomain::factory()->for($site)->create([
        'domain' => 'acme.example',
        'resend_domain_id' => null,
        'status' => 'failed',
        'check_error' => 'The acme.example domain has been registered already.',
    ]);
    $site->update(['sending_domain_id' => $taken->id, 'relay_from_address' => 'hello@acme.example']);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('In use elsewhere')
        ->assertSee('Use notifications.acme.example')
        ->assertSee('name="replaces" value="' . $taken->id . '"', false)
        ->assertDontSee('has been registered already');

    Http::fake([
        'https://api.resend.test/domains' => Http::response(['id' => 'dom_456', 'name' => 'notifications.acme.example', 'status' => 'not_started', 'records' => []], 201),
    ]);

    $this->actingAs($user)
        ->post(route('sites.email.domains.store', $site->slug), ['domain' => 'notifications.acme.example', 'region' => 'eu-west-1', 'replaces' => $taken->id])
        ->assertRedirect()
        ->assertSessionHas('success');

    $site->refresh();
    expect($site->sendingDomains()->pluck('domain')->all())->toBe(['notifications.acme.example'])
        ->and($site->sendingDomain->domain)->toBe('notifications.acme.example')
        ->and($site->relay_from_address)->toBe('hello@notifications.acme.example');
});

test('a site cannot replace another site\'s sending domain', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, ['slug' => 'acme', 'name' => 'Acme']);
    $other = SiteSendingDomain::factory()->create(['domain' => 'atlas.example']);

    $this->actingAs($user)
        ->post(route('sites.email.domains.store', $site->slug), ['domain' => 'notifications.acme.example', 'region' => 'eu-west-1', 'replaces' => $other->id])
        ->assertSessionHasErrors('replaces', null, 'sendingDomain');

    expect($other->fresh())->not->toBeNull();
});

test('the runtime gives drupal the site\'s own key and sender like Laravel Cloud does', function (): void {
    $site = relaySite(emailCustomer(), [
        'relay_from_address' => 'hello@notifications.kestrel.test',
        'relay_from_name' => 'Kestrel',
        'resend_api_key' => 're_site_limited',
    ]);
    $domain = SiteSendingDomain::factory()->verified()->for($site)->create(['domain' => 'notifications.kestrel.test']);
    $site->update(['sending_domain_id' => $domain->id]);
    $env = $site->environments()->firstOrFail();

    $spec = (new RealSiteProvisioningService)->runtimeSpec($site->fresh(), $env);
    expect($spec['env'])
        ->RESEND_API_KEY->toBe('re_site_limited')
        ->MAIL_FROM_ADDRESS->toBe('hello@notifications.kestrel.test')
        ->MAIL_FROM_NAME->toBe('Kestrel');

    $site->update(['email_sending_enabled' => false]);
    $spec = (new RealSiteProvisioningService)->runtimeSpec($site->fresh(), $env);
    expect($spec['env'])->not->toHaveKey('RESEND_API_KEY')
        ->not->toHaveKey('MAIL_FROM_ADDRESS');
});

test('the scheduled check picks up domains Resend has verified and keys sites that have none', function (): void {
    $user = emailCustomer();
    $site = relaySite($user, ['relay_from_address' => 'hello@notifications.kestrel.test']);
    $domain = SiteSendingDomain::factory()->for($site)->create([
        'domain' => 'notifications.kestrel.test',
        'resend_domain_id' => 'dom_123',
        'status' => 'pending',
    ]);
    $site->update(['sending_domain_id' => $domain->id]);
    $abandoned = SiteSendingDomain::factory()
        ->for(Site::factory()->state(['email_sending_enabled' => false]))
        ->create(['status' => 'not_started']);
    $abandoned->forceFill(['created_at' => now()->subDays(5)])->save();
    Http::fake([
        'https://api.resend.test/domains/dom_123' => Http::response(resendDomainResponse('verified', 'verified')),
        'https://api.resend.test/api-keys' => Http::response(['id' => 'key_site', 'token' => 're_site_limited'], 201),
    ]);

    $this->artisan('lifna:check-sending-domains')->assertSuccessful();

    expect($domain->fresh()->isVerified())->toBeTrue()
        ->and($site->fresh()->resend_api_key_domain_id)->toBe('dom_123')
        ->and($this->provisioner->restarted)->toBe(['main']);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), (string) $abandoned->resend_domain_id));
});

test('the email card shows only the records still needed and folds the verified ones', function (): void {
    $user = emailCustomer();
    $site = relaySite($user);
    $records = resendDomainResponse('pending', 'verified')['records'];
    $records[0]['status'] = 'pending';
    $domain = SiteSendingDomain::factory()->for($site)->create(['domain' => 'notifications.kestrel.test', 'status' => 'pending', 'dns_records' => $records]);
    $site->update(['sending_domain_id' => $domain->id]);

    $this->actingAs($user)
        ->get(route('sites.settings', [$site->slug, 'tab' => 'email']))
        ->assertOk()
        ->assertSeeInOrder(['1. Choose who delivers your email', '2. Sending domain', '2 of 3 records verified, still needed:', 'data-copy-value="' . $records[0]['value'] . '"', 'Verified records', 'data-copy-value="' . $records[1]['value'] . '"', '3. Sender', 'People will see:'], false);
});
