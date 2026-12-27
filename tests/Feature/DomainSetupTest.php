<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\BunnyCdnService;
use App\Services\DomainVerifier;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** @param  array<string, array<int, array<string, mixed>>>  $answers  domain => DNS answers by record type */
function fakeDomainDns(array $answers): void
{
    app()->instance(DomainVerifier::class, new class($answers) extends DomainVerifier
    {
        /** @param  array<string, array<int, array<string, mixed>>>  $answers */
        public function __construct(private readonly array $answers) {}

        protected function dnsRecords(string $domain, int $type): array
        {
            return $this->answers[$domain][$type] ?? [];
        }

        protected function reverseDns(string $ip): ?string
        {
            return null;
        }
    });
}

/** Bunny with its real edge rule numbering: no index or 0 appends, and a new rule can't reuse a taken index. */
function fakeBunnyZone(?string $failCreateWith = null): stdClass
{
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);
    $zone = new stdClass;
    $zone->rules = [];
    $zone->hostnames = [];
    $zone->failCreateWith = $failCreateWith;

    Http::fake(function (Request $request) use ($zone) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'POST' && $path === '/pullzone') {
            return $zone->failCreateWith
                ? Http::response(['Message' => $zone->failCreateWith], 400)
                : Http::response(['Id' => 555, 'Name' => 'lifna-atlas', 'Hostnames' => [['Value' => 'lifna-atlas.b-cdn.net']]], 201);
        }
        if ($request->method() === 'GET' && $path === '/pullzone/555') {
            return Http::response(['DisableCookies' => false, 'EdgeRules' => $zone->rules]);
        }
        if ($path === '/pullzone/555/addHostname') {
            $zone->hostnames[] = $request['Hostname'];
        }
        if ($path === '/pullzone/555/edgerules/addOrUpdate') {
            $rule = $request->data();
            $taken = array_column($zone->rules, 'OrderIndex');
            $index = ($rule['OrderIndex'] ?? 0) ?: max([0, ...$taken]) + 1;
            if (in_array($index, $taken, true)) {
                return Http::response(['Message' => 'Order index must be unique'], 400);
            }
            $zone->rules[] = ['OrderIndex' => $index, 'Guid' => 'guid-' . $index] + $rule;

            return Http::response([], 201);
        }

        return Http::response([], 204);
    });

    return $zone;
}

function siteOnPod(User $user): Site
{
    config(['lifna.pod.domain' => 'lifna.site']);
    $site = Site::factory()->for($user)->create(['slug' => 'atlas', 'billing_status' => 'exempt', 'custom_domain' => null]);
    Environment::factory()->for($site)->create([
        'type' => 'production',
        'url' => 'https://atlas.lifna.site',
        'server_id' => Server::factory()->create(['provider' => 'hetzner'])->id,
    ]);

    return $site;
}

test('turning on the cdn creates every edge rule without clashing order indexes', function (): void {
    $zone = fakeBunnyZone();
    $user = User::factory()->create();
    $site = siteOnPod($user);
    SiteDomain::factory()->for($site)->create(['domain' => 'customer.test', 'is_primary' => true]);
    SiteDomain::factory()->for($site)->create(['domain' => 'www.customer.test']);

    $this->actingAs($user)->post(route('sites.cdn.enable', $site->slug))->assertSessionHasNoErrors();

    expect(array_column($zone->rules, 'Description'))->toBe(array_keys(app(BunnyCdnService::class)->drupalEdgeRules()))
        ->and($zone->hostnames)->toEqualCanonicalizing(['customer.test', 'www.customer.test'])
        ->and($site->fresh()->bunny_last_error)->toBeNull();
});

test('several redirects to the primary domain do not clash either', function (): void {
    $zone = fakeBunnyZone();
    $site = Site::factory()->create(['bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 555, 'bunny_cdn_hostname' => 'lifna-atlas.b-cdn.net']);
    foreach (['customer.test' => true, 'www.customer.test' => false, 'old.test' => false] as $domain => $primary) {
        SiteDomain::factory()->for($site)->create(['domain' => $domain, 'is_primary' => $primary, 'verified' => true, 'domain_status' => 'verified']);
    }

    app(BunnyCdnService::class)->syncCanonicalRedirects($site);

    expect($zone->rules)->toHaveCount(2);
});

test('trying again finishes a cdn setup that stopped part-way', function (): void {
    $zone = fakeBunnyZone();
    $user = User::factory()->create();
    $site = siteOnPod($user);
    $site->update([
        'bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 555, 'bunny_cdn_hostname' => 'lifna-atlas.b-cdn.net',
        'bunny_last_error' => 'Order index must be unique',
    ]);

    $this->actingAs($user)->get(route('sites.domains', $site->slug))->assertSee('data-cdn-error', false)->assertSee('Try again');
    $this->actingAs($user)->post(route('sites.cdn.enable', $site->slug))->assertSessionHasNoErrors();

    expect($zone->rules)->toHaveCount(4)->and($site->fresh()->bunny_last_error)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://api.bunny.net/pullzone');
});

test('adding a domain on a pod sets up its address first, so the record never changes', function (): void {
    fakeBunnyZone();
    fakeDomainDns([]);
    $user = User::factory()->create();
    $site = siteOnPod($user);

    $this->actingAs($user)->post(route('sites.domain', $site->slug), ['custom_domain' => 'customer.test'])
        ->assertSessionHasNoErrors()->assertSessionHas('success');

    expect($site->fresh()->hasBunnyCdn())->toBeTrue();
    $this->actingAs($user)->get(route('sites.domains', $site->slug))
        ->assertSeeInOrder(['ALIAS', 'data-copy-value="@"', 'data-copy-value="lifna-atlas.b-cdn.net"'], false)
        ->assertSee('customer.test is a root domain')
        ->assertDontSee('data-copy-value="atlas.lifna.site"', false);
});

test('no record is offered while the address is not ready, and the raw provider error stays out of the message', function (): void {
    $zone = fakeBunnyZone('Zone limit reached');
    fakeDomainDns([]);
    $user = User::factory()->create();
    $site = siteOnPod($user);

    $this->actingAs($user)->post(route('sites.domain', $site->slug), ['custom_domain' => 'www.customer.test'])
        ->assertSessionHas('warning', fn (string $message): bool => ! str_contains($message, 'Zone limit'));

    expect($site->domains()->count())->toBe(1)
        ->and(Action::where('site_id', $site->id)->where('type', 'cdn')->where('status', 'failed')->exists())->toBeTrue();
    $this->actingAs($user)->get(route('sites.domains', $site->slug))
        ->assertSee('Set up the address')
        ->assertDontSee('data-dns-records', false);

    $zone->failCreateWith = null;
    $this->actingAs($user)->post(route('sites.cdn.enable', $site->slug))->assertSessionHasNoErrors();
    $this->actingAs($user)->get(route('sites.domains', $site->slug))->assertSee('data-dns-records', false);
});

test('check now looks at every waiting domain and says what dns answers', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'atlas', 'billing_status' => 'active']);
    $target = 'atlas.' . config('lifna.domain');
    foreach (['customer.test' => true, 'www.customer.test' => false, 'shop.customer.test' => false] as $domain => $primary) {
        SiteDomain::factory()->for($site)->create(['domain' => $domain, 'is_primary' => $primary]);
    }
    fakeDomainDns([
        'customer.test' => [DNS_A => [['ip' => '203.0.113.9']]],
        'www.customer.test' => [DNS_CNAME => [['target' => $target . '.']]],
    ]);

    $this->actingAs($user)->post(route('sites.domains.verify-waiting', $site->slug))
        ->assertSessionHas('info', fn (string $message): bool => str_contains($message, 'customer.test and shop.customer.test'));

    $errors = $site->domains()->pluck('check_error', 'domain');
    expect($errors['customer.test'])->toBe('Points at 203.0.113.9, not at Lifna.')
        ->and($errors['www.customer.test'])->toBeNull()
        ->and($errors['shop.customer.test'])->toBe('No DNS record found yet.');
});

test('check now is closed to people who cannot change the site', function (): void {
    $site = Site::factory()->create();

    expect($this->actingAs(User::factory()->create())->post(route('sites.domains.verify-waiting', $site->slug))->status())->toBeIn([403, 404]);
});

test('the scheduled check also picks up domains that are not the primary one', function (): void {
    Queue::fake();
    $site = Site::factory()->create(['slug' => 'atlas', 'custom_domain' => null]);
    $domain = SiteDomain::factory()->for($site)->create(['domain' => 'www.customer.test']);
    fakeDomainDns(['www.customer.test' => [DNS_CNAME => [['target' => 'atlas.' . config('lifna.domain')]]]]);

    $this->artisan('lifna:verify-domains')->assertSuccessful();

    expect($domain->fresh()->verified)->toBeTrue();
});

test('dns records are named the way providers ask for them', function (string $domain, string $type, string $name): void {
    expect(app(DomainVerifier::class)->dnsRecord($domain, 'target.test'))
        ->toMatchArray(['type' => $type, 'name' => $name, 'value' => 'target.test']);
})->with([
    ['example.com', 'ALIAS', '@'],
    ['www.example.com', 'CNAME', 'www'],
    ['example.co.uk', 'ALIAS', '@'],
    ['shop.eu.example.co.uk', 'CNAME', 'shop.eu'],
]);

test('a site waiting for its first deployment does not offer a visit link that fails', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'atlas', 'billing_status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'drupal_installed_at' => null]);

    $this->actingAs($user)->get(route('sites.domains', $site->slug))
        ->assertSee('Production is not live yet')
        ->assertSee('Ready for the first deployment')
        ->assertDontSee('>Visit<', false);
});
