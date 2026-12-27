<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Infrastructure\ServerCatalogue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::forget('lifna.hetzner.catalogue.net');
    config()->set('lifna.dedicated.provider_vat_percent', 0);
    config()->set('lifna.dedicated.ipv4_monthly', []);
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'https://app.lifna.test',
        'lifna.hetzner.api_token' => 'hcloud-test-token',
        'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1',
        'lifna.dedicated.eur_to_gbp' => 1.0,
        'lifna.server_billing.management_percent' => 15,
        'lifna.server_billing.management_minimum_pence' => 2500,
        'lifna.dedicated.provider_backups' => true,
    ]);
    Http::fake([
        'api.hetzner.test/v1/locations*' => Http::response(['locations' => [
            ['name' => 'fsn1', 'city' => 'Falkenstein', 'country' => 'DE'],
            ['name' => 'hel1', 'city' => 'Helsinki', 'country' => 'FI'],
            ['name' => 'sin', 'city' => 'Singapore', 'country' => 'SG'],
        ]]),
        'api.hetzner.test/v1/server_types*' => Http::response(['server_types' => [
            ['name' => 'cx43', 'cores' => 8, 'memory' => 16.0, 'disk' => 160, 'architecture' => 'x86', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '11.9900']], ['location' => 'hel1', 'price_monthly' => ['net' => '11.9900']]]],
            ['name' => 'cx33', 'cores' => 4, 'memory' => 8.0, 'disk' => 80, 'architecture' => 'x86', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '6.4900']]]],
            ['name' => 'cx23', 'cores' => 2, 'memory' => 2.0, 'disk' => 40, 'architecture' => 'x86', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '3.4900']]]],
            ['name' => 'cax21', 'cores' => 4, 'memory' => 8.0, 'disk' => 80, 'architecture' => 'arm', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '6.4900']]]],
        ]]),
        'api.digitalocean.test/v2/regions*' => Http::response(['regions' => [
            ['slug' => 'lon1', 'name' => 'London 1', 'available' => true],
            ['slug' => 'ams3', 'name' => 'Amsterdam 3', 'available' => true],
            ['slug' => 'nyc2', 'name' => 'New York 2', 'available' => false],
        ]]),
        'api.digitalocean.test/v2/sizes*' => Http::response(['sizes' => [
            ['slug' => 's-4vcpu-8gb', 'vcpus' => 4, 'memory' => 8192, 'disk' => 160, 'price_monthly' => 48, 'available' => true, 'regions' => ['lon1', 'ams3']],
            ['slug' => 's-4vcpu-8gb-amd', 'vcpus' => 4, 'memory' => 8192, 'disk' => 160, 'price_monthly' => 56, 'available' => true, 'regions' => ['lon1']],
            ['slug' => 'g-2vcpu-8gb', 'vcpus' => 2, 'memory' => 8192, 'disk' => 25, 'price_monthly' => 63, 'available' => true, 'regions' => ['ams3']],
            ['slug' => 's-1vcpu-2gb', 'vcpus' => 1, 'memory' => 2048, 'disk' => 50, 'price_monthly' => 12, 'available' => true, 'regions' => ['lon1']],
        ]]),
        'api.digitalocean.test/v2/account/keys/*' => Http::response(['id' => 'not_found'], 404),
        'api.digitalocean.test/v2/account/keys' => Http::response(['ssh_key' => ['id' => 7]], 201),
        'api.digitalocean.test/v2/firewalls*' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['firewalls' => [['name' => 'someone-else']]])
            : Http::response(['firewall' => ['id' => 'fw-1']], 202),
        'api.digitalocean.test/v2/droplets' => Http::response(['droplet' => ['id' => 4242]], 202),
        'api.digitalocean.test/v2/droplets/4242' => Http::response(['droplet' => ['id' => 4242, 'networks' => [
            'v4' => [['ip_address' => '10.0.0.5', 'type' => 'private'], ['ip_address' => '203.0.113.9', 'type' => 'public']],
            'v6' => [['ip_address' => '2001:db8::9', 'type' => 'public']],
        ]]]),
        'api.hetzner.test/v1/*' => Http::response([], 500),
    ]);
    Cache::forget('lifna.digitalocean.catalogue');
    config([
        'lifna.digitalocean.api_url' => 'https://api.digitalocean.test/v2',
        'lifna.dedicated.usd_to_gbp' => 0.5,
    ]);
    $this->user = User::factory()->create();
});

test('dedicated prices are the provider cost in pounds plus the management fee, which has a minimum', function (): void {
    $catalogue = app(ServerCatalogue::class);

    expect($catalogue->customerPrice(649))->toBe(3149)
        ->and($catalogue->customerPrice(38900))->toBe(44735);

    config(['lifna.server_billing.management_percent' => 10, 'lifna.server_billing.management_minimum_pence' => 0]);
    expect($catalogue->customerPrice(1000))->toBe(1100);
});

test('the catalogue offers x86 sizes with at least 4 GB, cheapest first, only in regions that sell them', function (): void {
    $options = app(ServerCatalogue::class)->options('hetzner');

    expect(array_column($options['sizes'], 'name'))->toBe(['cx33', 'cx43'])
        ->and($options['sizes'][0]['price_pence'])->toBe(['fsn1' => 3279])
        ->and($options['sizes'][1]['cost_pence'])->toBe(['fsn1' => 1439, 'hel1' => 1439])
        ->and(array_column($options['regions'], 'name'))->toBe(['fsn1', 'hel1'])
        ->and(app(ServerCatalogue::class)->quote('hetzner', 'cx33', 'hel1'))->toBeNull();
});

test('prices use the day\'s ECB rate, cached, and fall back to the configured rate when it can\'t be fetched', function (): void {
    config(['lifna.exchange_rates_url' => 'https://rates.test/v1']);
    Cache::forget('lifna.exchange_rate.EUR.GBP');
    Http::fake(['rates.test/v1/latest*' => Http::response(['base' => 'EUR', 'rates' => ['GBP' => 0.5]])]);

    expect(app(App\Services\ExchangeRates::class)->toGbp('EUR'))->toBe(0.5)
        ->and(app(ServerCatalogue::class)->options('hetzner')['sizes'][0]['cost_pence'])->toBe(['fsn1' => 390]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'rates.test/v1/latest') && $request['base'] === 'EUR' && $request['symbols'] === 'GBP');

    Cache::forget('lifna.exchange_rate.USD.GBP');
    Http::fake(['rates.test/*' => Http::response([], 503)]);
    expect(app(App\Services\ExchangeRates::class)->toGbp('USD'))->toBe(0.5);
});

test('turning provider backups off takes their cost out of every price', function (): void {
    config(['lifna.dedicated.provider_backups' => false]);

    expect(app(ServerCatalogue::class)->options('hetzner')['sizes'][0]['cost_pence'])->toBe(['fsn1' => 649]);
});

test('a provider without an api token shows as coming soon and cannot be ordered', function (): void {
    $providers = app(ServerCatalogue::class)->providers();

    expect($providers['hetzner']['available'])->toBeTrue()
        ->and($providers['digitalocean']['available'])->toBeFalse();

    config(['lifna.dedicated.customer_providers' => ['hetzner', 'digitalocean']]);
    $this->actingAs($this->user)->post(route('servers.store'), ['name' => 'Box', 'provider' => 'digitalocean', 'server_type' => 's-4vcpu-8gb', 'location' => 'lon1'])
        ->assertSessionHasErrors('provider');
});

test('digitalocean offers its standard droplets in pounds, with london', function (): void {
    config(['lifna.digitalocean.api_token' => 'do-test-token']);

    $options = app(ServerCatalogue::class)->options('digitalocean');

    expect(array_column($options['regions'], 'name'))->toBe(['lon1', 'ams3'])
        ->and($options['regions'][0])->toBe(['name' => 'lon1', 'city' => 'London', 'country' => 'GB'])
        ->and(array_column($options['sizes'], 'name'))->toBe(['s-4vcpu-8gb', 'g-2vcpu-8gb'])
        ->and($options['sizes'][0]['cost_pence'])->toBe(['lon1' => 3120, 'ams3' => 3120])
        ->and($options['sizes'][0]['price_pence'])->toBe(['lon1' => 5620, 'ams3' => 5620])
        ->and($options['sizes'][1]['family'])->toBe('Dedicated vCPU');
});

test('a digitalocean order is created as a droplet when approved, and picks up its address once it boots', function (): void {
    config(['lifna.digitalocean.api_token' => 'do-test-token', 'lifna.pod.agent_version' => 'v0.1.0', 'lifna.dedicated.customer_providers' => ['hetzner', 'digitalocean']]);
    $this->actingAs($this->user)->post(route('servers.store'), ['provider' => 'digitalocean', 'server_type' => 's-4vcpu-8gb', 'location' => 'lon1'])
        ->assertSessionHasNoErrors();
    $server = Server::where('name', 'server-1')->sole();
    expect($server->provider)->toBe('digitalocean')->and($server->monthly_price_pence)->toBe(5620)
        ->and($server->cost_currency)->toBe('USD');

    app(App\Services\Infrastructure\PodHostService::class)->approve($server);

    expect($server->fresh()->provider_server_id)->toBe('4242');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/droplets')
        && $request['size'] === 's-4vcpu-8gb' && $request['region'] === 'lon1' && $request['image'] === 'ubuntu-24-04-x64'
        && $request['backups'] === true && $request['backup_policy']['plan'] === 'daily'
        && $request['ssh_keys'] === [App\Models\PlatformSshKey::sole()->fingerprint_md5]
        && str_contains((string) $request['user_data'], 'lpe_'));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/account/keys')
        && str_starts_with((string) $request['public_key'], 'ssh-ed25519 ') && $request['name'] === 'lifna-cloud');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/firewalls')
        && $request['name'] === 'lifna-pods' && $request['tags'] === ['lifna-pod']
        && collect($request['inbound_rules'])->pluck('ports')->filter()->values()->all() === ['22', '80', '443']
        && $request['outbound_rules'][0] === ['protocol' => 'tcp', 'ports' => 'all', 'destinations' => ['addresses' => ['0.0.0.0/0', '::/0']]]);

    app(App\Services\Infrastructure\PodHostService::class)->refreshAddresses($server->fresh());
    expect($server->fresh()->public_ipv4)->toBe('203.0.113.9')->and($server->fresh()->public_ipv6)->toBe('2001:db8::9');
});

test('customers pick a region and size on the add a server page', function (): void {
    $this->actingAs($this->user)->get(route('servers.create', ['return_to' => 'sites.create']))
        ->assertOk()
        ->assertSee('Hetzner Cloud')
        ->assertSee('Falkenstein')
        ->assertSeeInOrder(['CX33', 'CX43'])
        ->assertSee('"fsn1":3279', false)
        ->assertSee('name="return_to" value="sites.create"', false);
});

test('the order form asks what will run on the server and recommends a size for each answer', function (): void {
    $html = (string) $this->actingAs($this->user)->get(route('servers.create'))->assertOk()
        ->assertSee('What will you run on it?')
        ->assertSee('One or two small sites')
        ->getContent();

    preg_match('/const recommendations = JSON\.parse\(\'(.*?)\'\)|const recommendations = (\{.*?\});/s', $html, $found);
    $json = ($found[1] ?? '') !== '' ? json_decode('"' . $found[1] . '"') : $found[2];
    expect(json_decode((string) $json, true)['hetzner'])->toMatchArray([
        'fsn1' => ['small' => 'cx33', 'several' => 'cx33', 'shop' => 'cx43', 'large' => 'cx43'],
        'hel1' => ['small' => 'cx43', 'several' => 'cx43', 'shop' => 'cx43', 'large' => 'cx43'],
    ]);
});

test('ordering a server records it for approval at the quoted price without creating anything at the provider', function (): void {
    $this->actingAs($this->user)->post(route('servers.store'), [
        'provider' => 'hetzner', 'server_type' => 'cx43', 'location' => 'hel1', 'return_to' => 'sites.create',
    ])->assertRedirect(route('servers.index'))->assertSessionHas('return_to_site', true);

    $server = Server::where('name', 'server-1')->sole();
    expect($server->user_id)->toBe($this->user->id)
        ->and($server->isAwaitingApproval())->toBeTrue()
        ->and($server->provider_server_type)->toBe('cx43')
        ->and($server->provider_location)->toBe('hel1')
        ->and($server->monthly_price_pence)->toBe(3939)
        ->and($server->monthly_cost_minor)->toBe(1439)
        ->and($server->cost_currency)->toBe('EUR');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');

    $this->actingAs($this->user)->get(route('servers.index'))->assertSee('Order received')->assertSee('£39.39 / month')->assertSee('Back to new site');
});

test('a size the region does not sell cannot be ordered', function (): void {
    $this->actingAs($this->user)->post(route('servers.store'), ['name' => 'Box', 'provider' => 'hetzner', 'server_type' => 'cx33', 'location' => 'hel1'])
        ->assertSessionHasErrors('server_type');

    expect(Server::count())->toBe(0);
});

test('customers can cancel an order before it is approved', function (): void {
    $order = Server::factory()->create(['provider' => 'hetzner', 'status' => 'pending', 'user_id' => $this->user->id, 'ordered_at' => now(), 'provider_server_id' => null]);

    $this->actingAs($this->user)->delete(route('servers.destroy', $order))
        ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Cancelled the order'));
    expect($order->fresh()->isRevoked())->toBeTrue();
});

test('the new site page offers only the customer\'s servers, even where Core could run sites itself', function (): void {
    config(['lifna.docker.enabled' => true]);
    Server::factory()->create(['name' => 'Ready box', 'status' => 'active', 'user_id' => $this->user->id, 'capabilities' => ['environment.ensure@1']]);
    Server::factory()->create(['name' => 'Ordered box', 'provider' => 'hetzner', 'status' => 'pending', 'user_id' => $this->user->id, 'ordered_at' => now()]);
    Server::factory()->create(['name' => 'Not mine', 'status' => 'active', 'user_id' => User::factory()->create()->id]);

    $this->actingAs($this->user)->get(route('sites.create'))
        ->assertOk()
        ->assertSee('Where it runs')
        ->assertDontSee('Shared hosting')
        ->assertDontSee('name="hosting"', false)
        ->assertSee('Ready box')
        ->assertSee('Ordered box')
        ->assertSee('Order received')
        ->assertDontSee('Not mine');
});

test('a dedicated site is created on the server the customer picked', function (): void {
    $server = Server::factory()->create(['status' => 'active', 'user_id' => $this->user->id, 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);

    $this->actingAs($this->user)->post(route('sites.store'), [
        'starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated', 'server_id' => $server->id,
    ])->assertRedirect(route('sites.show', 'acme'));

    $site = Site::where('slug', 'acme')->sole();
    expect($site->hosting)->toBe('dedicated')
        ->and($site->server_id)->toBe($server->id)
        ->and($site->db_driver)->toBe('mariadb')
        ->and($site->isDedicated())->toBeTrue()
        ->and($site->billing_status)->toBe('server')
        ->and($site->trial_ends_at)->toBeNull();
});

test('a dedicated site needs one of the customer\'s own servers that is ready', function (): void {
    $theirs = Server::factory()->create(['status' => 'active', 'user_id' => User::factory()->create()->id, 'capabilities' => ['environment.ensure@1']]);
    $pending = Server::factory()->create(['name' => 'New box', 'status' => 'pending', 'user_id' => $this->user->id]);

    $this->actingAs($this->user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated'])
        ->assertSessionHasErrors('server_id');
    $this->actingAs($this->user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated', 'server_id' => $theirs->id])
        ->assertSessionHasErrors(['server_id' => 'Choose one of your servers.']);
    $this->actingAs($this->user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated', 'server_id' => $pending->id])
        ->assertSessionHasErrors(['server_id' => "New box isn't ready to host sites yet. Pick another server, or wait until it shows Online."]);

    expect(Site::where('slug', 'acme')->exists())->toBeFalse();
});

test('a first site is told to add a server, not that everything is ready', function (): void {
    $this->actingAs($this->user)->get(route('sites.create'))->assertOk()
        ->assertSee('You have no servers yet')
        ->assertDontSee('Give it a name and create it');

    Server::factory()->create(['status' => 'active', 'user_id' => $this->user->id, 'capabilities' => ['environment.ensure@1']]);
    $this->actingAs($this->user)->get(route('sites.create'))->assertSee('Give it a name and create it');
});

test('a server kept for previews is not offered for a new site, and is refused if asked for', function (): void {
    $previews = Server::factory()->create(['name' => 'copies-box', 'pool' => 'preview', 'status' => 'active', 'user_id' => $this->user->id, 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);
    $this->actingAs($this->user)->get(route('sites.create'))->assertOk()
        ->assertDontSee('copies-box')
        ->assertSee('Your servers are kept for previews and staging')
        ->assertDontSee('You have no servers yet');
    $this->get(route('servers.show', $previews))->assertOk()->assertDontSee('New site on this server');
    $this->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'type' => 'new', 'server_id' => $previews->id])
        ->assertSessionHasErrors(['server_id' => 'copies-box is kept for previews and staging. Pick another server for the live site, or add one.']);
    expect(Site::count())->toBe(0);

    Server::factory()->create(['name' => 'live-box', 'pool' => 'production', 'status' => 'active', 'user_id' => $this->user->id, 'capabilities' => ['environment.ensure@1']]);
    $this->flushSession();
    $this->actingAs($this->user)->get(route('sites.create'))->assertSee('live-box')
        ->assertDontSee('data-server-option="' . $previews->slug, false)->assertSeeInOrder(['Staging and previews', 'copies-box']);
});

test('no site is created on shared servers, whatever the request asks for', function (): void {
    config(['lifna.docker.enabled' => true]);
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);

    $this->actingAs($this->user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'shared'])
        ->assertSessionHasErrors(['server_id' => 'Pick one of your servers for this site, or order one first.']);

    expect(Site::count())->toBe(0);
});

test('each customer price breaks down into server, daily backups and lifna management that add up to the total', function (): void {
    $sizes = app(ServerCatalogue::class)->options('hetzner')['sizes'];
    $cx33 = collect($sizes)->firstWhere('name', 'cx33');

    expect($cx33['cost_breakdown']['fsn1'])->toBe(['server' => 649, 'backups' => 130])
        ->and($cx33['price_breakdown']['fsn1'])->toBe(['server' => 649, 'backups' => 130, 'management' => 2500])
        ->and($cx33['price_pence']['fsn1'])->toBe(3279);
    foreach ($sizes as $size) {
        foreach ($size['price_breakdown'] as $region => $lines) {
            expect(array_sum($lines))->toBe($size['price_pence'][$region]);
        }
    }

    $this->actingAs($this->user)->get(route('servers.create'))
        ->assertSee('Daily backups, kept 7 days')
        ->assertSee('Lifna management')
        ->assertSee('per month, all in')
        ->assertSee('"management":2500', false);
});

test('lifna names a customer\'s server after their own, and ignores a typed name', function (): void {
    Server::factory()->create(['name' => 'Server 1', 'user_id' => $this->user->id, 'status' => 'active']);
    Server::factory()->create(['name' => 'server-7', 'status' => 'active']);

    $this->actingAs($this->user)->get(route('servers.create'))->assertSee('value="server-2"', false)->assertDontSee('name="name"', false);

    $this->actingAs($this->user)->post(route('servers.store'), [
        'name' => 'Big Box', 'provider' => 'hetzner', 'server_type' => 'cx43', 'location' => 'hel1',
    ])->assertRedirect(route('servers.index'));
    expect(Server::where('user_id', $this->user->id)->pluck('name')->sort()->values()->all())->toBe(['Server 1', 'server-2']);
});

test('customers are only offered Hetzner, with nothing to choose between', function (string $url): void {
    config(['lifna.digitalocean.api_token' => 'do-test-token']);
    $html = (string) $this->actingAs($this->user)->get($url)->assertOk()->getContent();

    expect($html)->toContain('data-server-responsibilities')
        ->toContain('<input type="hidden" name="provider" value="hetzner"')
        ->toContain('Falkenstein')
        ->not->toContain('Where should it run?')
        ->not->toContain('DigitalOcean')
        ->not->toContain('Amazon Web Services')
        ->not->toContain('Google Cloud')
        ->not->toContain('our own server');
})->with(['/servers/create', '/servers/create?provider=manual', '/servers/create?provider=digitalocean']);

test('customers are told when no server can be ordered, and cannot send the form', function (): void {
    config(['lifna.hetzner.api_token' => null]);

    $this->actingAs($this->user)->get(route('servers.create'))->assertOk()
        ->assertSee('Servers can\'t be ordered at the moment', false)
        ->assertSeeInOrder(['data-server-order', 'disabled', 'data-submit-label'], false);
});

test('switching providers back on brings back the choice, with each provider\'s name beside its mark', function (): void {
    config(['lifna.digitalocean.api_token' => 'do-test-token', 'lifna.dedicated.customer_providers' => ['hetzner', 'digitalocean', 'manual']]);
    $html = (string) $this->actingAs($this->user)->get(route('servers.create'))->assertOk()
        ->assertSee('Where should it run?')->assertSee('Your own server')->assertSee('How connecting works')->getContent();

    expect($html)->toMatch('/data-provider-option="hetzner".*?data-brand-logo="hetzner"/s')
        ->toMatch('/data-provider-option="digitalocean".*?data-brand-logo="digitalocean"/s')
        ->toContain('data-provider-option="manual"');
});

test('in a demo, connecting a server is simulated and never issues an enrolment token', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.pod.enabled' => true]);

    $this->actingAs($this->user)->post(route('servers.store'), ['provider' => 'manual'])->assertRedirect(route('servers.index'))
        ->assertSessionMissing('install_command');

    $server = Server::where('user_id', $this->user->id)->latest('id')->firstOrFail();
    expect($server->status)->toBe('active')
        ->and($server->canHostNewSites())->toBeTrue()
        ->and(App\Models\PodEnrolmentToken::count())->toBe(0);
});

test('a server price covers the VAT and IPv4 address the provider charges Lifna', function (): void {
    config()->set('lifna.dedicated.provider_vat_percent', 20);
    config()->set('lifna.dedicated.ipv4_monthly', ['hetzner' => 0.50]);

    $size = collect(app(ServerCatalogue::class)->options('hetzner')['sizes'])->firstWhere('name', 'cx33');

    // (6.49 + 0.50) and 20% of 6.49 for backups, both with 20% VAT.
    expect($size['cost_breakdown']['fsn1'])->toBe(['server' => 839, 'backups' => 156])
        ->and($size['provider_cost']['fsn1'])->toBe(['minor' => 995, 'currency' => 'EUR']);
});
