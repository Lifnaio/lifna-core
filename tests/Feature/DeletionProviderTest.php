<?php

declare(strict_types=1);

use App\Models\DeletionRequest;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteSendingDomain;
use App\Models\User;
use App\Services\DeletionService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('s3');
    Cache::flush();
    config([
        'lifna.domain' => 'lifna.test-zone',
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.test',
        'lifna.resend.api_key' => 're_full_access',
        'lifna.resend.base_url' => 'https://api.resend.test',
    ]);
    $this->bunnyStatus = 204;
    $this->resendStatus = 200;
    $this->dnsRecords = [];
    Http::preventStrayRequests();
    Http::fake([
        'api.bunny.test/pullzone/*' => fn () => $this->bunnyStatus === 0
            ? throw new ConnectionException('Connection timed out')
            : Http::response($this->bunnyStatus >= 400 ? ['Message' => 'Bunny said no'] : null, $this->bunnyStatus),
        'api.bunny.test/dnszone?*' => Http::response(['Items' => [['Id' => 7, 'Domain' => 'lifna.test-zone']]]),
        'api.bunny.test/dnszone/7' => fn () => Http::response(['Id' => 7, 'Records' => $this->dnsRecords]),
        'api.bunny.test/dnszone/7/records/*' => Http::response(null, 204),
        'api.resend.test/*' => fn () => Http::response(['message' => 'Resend said no'], $this->resendStatus),
    ]);
});

function siteWithProviders(array $attributes = []): Site
{
    $site = Site::factory()->create([
        'slug' => 'acme', 'name' => 'Acme', 'status' => 'active', 'user_id' => User::factory()->create()->id,
        'bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 4242, 'bunny_pull_zone_name' => 'lifna-acme-1', 'bunny_cdn_hostname' => 'lifna-acme-1.b-cdn.net',
        'resend_api_key_id' => 'key-1', 'resend_api_key' => 're_site', 'resend_api_key_domain_id' => 'dom-1', ...$attributes,
    ]);
    Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production']);
    foreach (['acme.example' => 'dom-1', 'news.acme.example' => 'dom-2'] as $domain => $id) {
        SiteSendingDomain::factory()->for($site)->create(['domain' => $domain, 'resend_domain_id' => $id]);
    }

    return $site;
}

function deleteWithProviders(Site $site): DeletionRequest
{
    $service = app(DeletionService::class);
    $request = $service->requestSiteDeletion($site->user, $site);
    $service->processSiteDeletion($request);

    return $request->fresh();
}

/** @return list<string> */
function deletedUrls(): array
{
    return Http::recorded(fn (Request $r): bool => $r->method() === 'DELETE')->map(fn (array $pair): string => $pair[0]->url())->values()->all();
}

test('deleting a site removes its pull zone, sending key and sending domains, and nobody else\'s', function (): void {
    $site = siteWithProviders();
    $other = Site::factory()->create(['bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 99, 'resend_api_key_id' => 'key-9']);
    SiteSendingDomain::factory()->for($other)->create(['domain' => 'atlas.example', 'resend_domain_id' => 'dom-9']);

    $request = deleteWithProviders($site);

    expect($request->status)->toBe('completed')
        ->and($request->processing_log)->toContain('Deleted Bunny pull zone: lifna-acme-1')
        ->and($request->processing_log)->toContain('Deleted Resend sending domain: acme.example')
        ->and(Site::withTrashed()->find($site->id))->toBeNull()
        ->and($other->fresh()->bunny_pull_zone_id)->toEqual(99)
        ->and(deletedUrls())->toEqualCanonicalizing([
            'https://api.bunny.test/pullzone/4242',
            'https://api.resend.test/api-keys/key-1',
            'https://api.resend.test/domains/dom-1',
            'https://api.resend.test/domains/dom-2',
        ]);
});

test('settings that are already gone count as removed', function (): void {
    $this->bunnyStatus = $this->resendStatus = 404;

    expect(deleteWithProviders(siteWithProviders())->status)->toBe('completed');
});

test('the site stays while a provider refuses, and the next try only does what is left', function (int $bunnyStatus): void {
    $site = siteWithProviders();
    $this->bunnyStatus = $bunnyStatus;

    $request = deleteWithProviders($site);

    expect($request->isWaiting())->toBeTrue()
        ->and($request->waiting_reason)->toBe('The site is off its servers, but its CDN settings could not be removed yet.')
        ->and($request->processing_log)->toContain('Could not remove Bunny pull zone lifna-acme-1')
        ->and($site->fresh()->bunny_pull_zone_id)->toEqual(4242)
        ->and($site->fresh()->resend_api_key_id)->toBeNull()
        ->and($site->sendingDomains()->count())->toBe(0);
    $this->actingAs($site->user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('This site is not deleted yet')->assertSee('its CDN settings could not be removed yet');

    $this->bunnyStatus = 204;
    $before = count(deletedUrls());
    $this->travel(1)->hours();
    $this->artisan('lifna:process-deletions --waiting')->assertSuccessful();

    expect($request->fresh()->status)->toBe('completed')
        ->and(array_slice(deletedUrls(), $before))->toBe(['https://api.bunny.test/pullzone/4242'])
        ->and(Site::withTrashed()->find($site->id))->toBeNull();
})->with(['refused' => 500, 'unreachable' => 0]);

test('a Resend failure holds the deletion up and keeps the domain ids', function (): void {
    $site = siteWithProviders();
    $this->resendStatus = 500;

    $request = deleteWithProviders($site);

    expect($request->waiting_reason)->toContain('its email sending settings could not be removed yet')
        ->and($site->sendingDomains()->pluck('resend_domain_id')->all())->toEqualCanonicalizing(['dom-1', 'dom-2'])
        ->and($site->fresh()->resend_api_key_id)->toBe('key-1');
});

test('a site can be deleted when Bunny and Resend are not set up, and the log names what was left', function (): void {
    config(['lifna.bunny.enabled' => false, 'lifna.resend.api_key' => null]);

    $request = deleteWithProviders(siteWithProviders());

    expect($request->status)->toBe('completed')
        ->and($request->processing_log)->toContain('pull zone lifna-acme-1 was not removed')
        ->and($request->processing_log)->toContain('sending key and domains were not removed');
    Http::assertNothingSent();
});

test('the DNS record of an environment on a disconnected server is removed', function (): void {
    config(['lifna.pod.enabled' => true, 'lifna.pod.dns' => 'bunny']);
    $this->dnsRecords = [
        ['Id' => 11, 'Type' => 0, 'Name' => 'acme', 'Value' => '203.0.113.10'],
        ['Id' => 12, 'Type' => 0, 'Name' => 'atlas', 'Value' => '203.0.113.10'],
    ];
    $site = siteWithProviders();
    $server = Server::factory()->create(['public_ipv4' => '203.0.113.10', 'status' => 'revoked']);
    $site->environments()->update(['server_id' => $server->id, 'url' => 'https://acme.lifna.test-zone']);
    expect($server->isRevoked())->toBeTrue();

    expect(deleteWithProviders($site)->status)->toBe('completed')
        ->and(deletedUrls())->toContain('https://api.bunny.test/dnszone/7/records/11')
        ->and(deletedUrls())->not->toContain('https://api.bunny.test/dnszone/7/records/12');
});
