<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

test('proxy https requests keep generated redirects secure', function (): void {
    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.2',
        'HTTP_HOST' => 'app.lifna.io',
        'HTTP_X_FORWARDED_HOST' => 'app.lifna.io',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_PORT' => '443',
    ])
        ->get('/sites')
        ->assertRedirect('https://app.lifna.io/login');
});

test('marketing homepage leads with Drupal on the customer\'s own server', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Drupal on your own cloud server, without the server work.')
        ->assertSee('Create an account')
        ->assertSee('Preview environments')
        ->assertSee('There is no charge per visit')
        ->assertDontSee('Managed Drupal hosting')
        ->assertDontSee('hosted in the EU');
});

test('marketing homepage explains what servers can do today', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('id="servers"', false)
        ->assertSeeInOrder(['What you can do with your servers', 'Run several sites on one server', 'Put a new site on the quietest server', 'Let a server grow by itself', 'Some things you can’t do yet']);
});

// Customers can't do these yet: only an admin moves environments, and a site keeps all of them on one server.
test('marketing homepage keeps unbuilt server features on the roadmap', function (): void {
    $html = $this->get(route('welcome'))->assertOk()->getContent();
    $available = Str::between($html, 'id="servers"', 'id="roadmap"');
    $roadmap = Str::between($html, 'id="roadmap"', '</section>');

    expect($available)->toContain('Keep staging apart from production');
    foreach (['Move a site between your servers', 'Balance sites across servers', 'Auto scaling', 'MySQL and Valkey servers', 'Worker servers'] as $title) {
        expect($roadmap)->toContain($title)
            ->and($available)->not->toContain($title);
    }
    expect($roadmap)->not->toContain('data-status="available"')
        ->and($available)->not->toContain('data-status="planned"');
});

test('marketing homepage lists New Relic and Blackfire as planned', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('id="roadmap"', false)
        ->assertSee('data-status="planned"', false)
        ->assertSeeInOrder(['Coming next', 'New Relic', 'Blackfire']);
});

test('marketing homepage links to sign in, the migration guide and the rest of Lifna', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('href="' . route('login') . '"', false)
        ->assertSee('href="' . route('migrate') . '"', false)
        ->assertSee('href="' . route('pricing') . '"', false)
        ->assertSee('href="' . route('marketing.providers') . '"', false)
        ->assertSee('href="' . route('marketing.security') . '"', false)
        ->assertSee('href="https://pilot.lifna.io"', false)
        ->assertSee('Workers and scheduled jobs')
        ->assertSee('brew install lifnaio/tap/lifna');
});

// The page must describe what PreparePilotSecurityUpdateJob does today, not the planned default.
test('the security page is honest about automatic merges', function (): void {
    $this->get(route('marketing.security'))
        ->assertOk()
        ->assertSee('merge')
        ->assertSee('data-status="development"', false);

    $this->get(route('welcome'))->assertSee('A security update can merge into your repository by itself');
});

test('logged in users visiting marketing homepage are sent to their sites', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('welcome'))
        ->assertRedirect(route('sites.index'));
});

test('migration page walks through moving a site', function (): void {
    $this->get(route('migrate'))
        ->assertOk()
        ->assertSee('Move your Drupal site in four steps.')
        ->assertSee('ddev push lifna')
        ->assertSee('href="' . route('docs.setting-up-a-site') . '"', false)
        ->assertSee('Create an account');
});

test('legal marketing pages render', function (string $route, string $expectedText): void {
    $this->get(route($route))
        ->assertOk()
        ->assertSee($expectedText)
        ->assertDontSee('Placeholder');
})->with([
    ['privacy', 'Privacy Policy'],
    ['terms', 'Terms of Service'],
    ['dpa', 'Data Processing Agreement'],
    ['cookies', 'Cookie Policy'],
    ['subprocessors', 'Subprocessors'],
    ['access', 'What Lifna can access'],
]);

// Regions are the customer's choice and include the US and Singapore, so no page may promise EU-only hosting.
test('the terms and privacy policy show the company details once its number is set', function (): void {
    $this->get(route('privacy'))->assertOk()->assertDontSee('Company number');
    $this->get(route('terms'))->assertOk()->assertDontSee('company number');

    config()->set('lifna.legal.company_name', 'Example Hosting Ltd');
    config()->set('lifna.legal.company_number', '01234567');
    config()->set('lifna.legal.registered_address', '1 Example Street, Leeds');

    $this->get(route('privacy'))
        ->assertSee('Legal entity: Example Hosting Ltd')
        ->assertSee('Company number: 01234567, registered in England and Wales')
        ->assertSee('1 Example Street, Leeds');
    $this->get(route('terms'))
        ->assertSee('Example Hosting Ltd is registered in England and Wales, company number 01234567.')
        ->assertSee('1 Example Street, Leeds');
});

test('privacy pages say where data goes', function (): void {
    foreach (['privacy', 'dpa', 'subprocessors', 'access'] as $page) {
        $this->get(route($page))->assertOk()->assertDontSee('in the EU')->assertDontSee('EU Hetzner');
    }
    $this->get(route('privacy'))
        ->assertSee('Finland, the United States and Singapore')
        ->assertSee(route('access'), false)
        ->assertSee('within 30 days');
    $this->get(route('subprocessors'))
        ->assertSee('Cloudflare, Inc.')
        ->assertSee('bunny.net')
        ->assertDontSee('OpenAI');

    config()->set('lifna.features.client_access', true);
    config()->set('lifna.ai.openai_api_key', 'test');
    $this->get(route('subprocessors'))->assertSee('OpenAI');
});

// Change this together with the page when administrators can no longer open a site without the customer's approval.
test('the access page is honest about what administrators can open', function (): void {
    $this->get(route('access'))
        ->assertOk()
        ->assertSee('id="administrators"', false)
        ->assertSee('until you give them access')
        ->assertDontSee('This does not need your approval first.')
        ->assertSee('id="outside-the-dashboard"', false);

    $this->get(route('welcome'))->assertSee(route('access'), false);
    $this->get('/sitemap.xml')->assertSee('/what-lifna-can-access');
});

test('the cookie policy names the session cookie this site really sets', function (): void {
    config()->set('session.cookie', 'example_session');

    $this->get(route('cookies'))->assertSee('example_session')->assertSee('__cf_bm');
});

test('security contact file is published', function (): void {
    $this->get(route('security.txt'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Contact: mailto:' . config('lifna.legal.security_email'));
});

test('public setup guide explains site and Git onboarding', function (): void {
    $this->get(route('docs.index'))
        ->assertOk()
        ->assertSee('Build and run Drupal sites on Lifna.')
        ->assertSee('Start here')
        ->assertSee('Guides by topic')
        ->assertSee(route('docs.guides.show', 'create-a-site'), false)
        ->assertSee(route('docs.setting-up-a-site'), false)
        ->assertSee(route('docs.php'), false);

    $this->get(route('docs.setting-up-a-site'))
        ->assertOk()
        ->assertSee('Setting up a Drupal site on Lifna')
        ->assertSee('Supported runtimes and databases')
        ->assertSee('PHP')
        ->assertSee('8.4 and 8.5')
        ->assertSee('MariaDB 11')
        ->assertSee('Get a site ready locally')
        ->assertSee('Connect GitHub')
        ->assertSee('Import from GitHub')
        ->assertSee('Add environment variables')
        ->assertSee('Set up email delivery')
        ->assertSee('Lifna relay')
        ->assertSee('Custom SMTP')
        ->assertSee('Use the Lifna relay with Drupal')
        ->assertSee('Sending domain')
        ->assertSee('Verify records')
        ->assertSee('its own PHP version')
        ->assertDontSee('applies to every environment')
        ->assertDontSee('lifna.ddev.site')
        ->assertSee('Symfony Mailer')
        ->assertSee('Webform PHP mailer')
        ->assertSee('Default PHP Mailer')
        ->assertSee('SPF, DKIM, and DMARC')
        ->assertSee('Mailpit')
        ->assertSee('Launch checklist')
        ->assertSee('Go live');
});

test('docs share the navigation, footer and bundled icons of the marketing pages', function (string $route): void {
    $this->get(route($route))
        ->assertOk()
        ->assertSee('aria-label="Lifna sites"', false)
        ->assertSee('aria-label="All pages"', false)
        ->assertSeeInOrder(['aria-label="Main"', 'aria-current="page"', 'Docs'], false)
        ->assertDontSee('code.iconify.design', false)
        ->assertSee('Create an account');

    $this->actingAs(User::factory()->create())->get(route($route))->assertOk()
        ->assertSee('Your sites')
        ->assertDontSee('Create an account');
})->with(['docs.index', 'docs.guides.index', 'docs.setting-up-a-site', 'docs.php']);

test('a reference page lists its own sections and offers to copy its commands', function (string $route): void {
    $content = (string) $this->get(route($route))->assertOk()->assertSee('data-lifna-copy="command-1"', false)->getContent();

    preg_match('~<ul[^>]*data-contents.*?</ul>~s', $content, $contents);
    preg_match_all('/href="#([^"]+)"/', $contents[0], $links);
    preg_match_all('/<h2 id="([^"]+)">/', $content, $headings);
    expect($links[1])->not->toBeEmpty()->toBe($headings[1]);
})->with(['docs.setting-up-a-site', 'docs.php']);

test('public php reference explains supported versions and runtime details', function (): void {
    $this->get(route('docs.php'))
        ->assertOk()
        ->assertSee('PHP on Lifna')
        ->assertSee('Supported PHP versions')
        ->assertSee('PHP 8.4')
        ->assertSee('Default and recommended')
        ->assertSee('PHP 8.5')
        ->assertSee('PHP 8.3')
        ->assertSee('Existing sites only')
        ->assertSee('Security support until 31 Dec 2027', false)
        ->assertSee('Each environment runs its own PHP version')
        ->assertSee('Environment settings')
        ->assertDontSee('site-wide')
        ->assertSee('pdo_mysql')
        ->assertSee('Composer 2')
        ->assertSee('memory_limit')
        ->assertSee('1024M')
        ->assertSee('MariaDB 11')
        ->assertSee('Upgrade checklist');
});

test('the logo names the product in purple after Lifna', function (): void {
    $html = Blade::render('<x-logo />');

    expect($html)->toContain('Lifna')
        ->toContain('data-logo-product')
        ->toContain('text-accent-fg')
        ->toContain('Cloud');

    expect(Blade::render('<x-logo product="" />'))->not->toContain('data-logo-product');
});

test('the logo does not repeat the product when the app name already has it', function (): void {
    config()->set('app.name', 'Lifna Cloud');

    $html = Blade::render('<x-logo />');

    expect(substr_count($html, 'Cloud'))->toBe(1)
        ->and($html)->toContain('Lifna');
});

test('walkthroughs can be stepped through by hand', function (string $route): void {
    $this->get(route($route))
        ->assertOk()
        ->assertSeeInOrder(['data-play', 'Pause', 'data-previous', 'Previous', 'data-next', 'Next step', 'Read the walkthrough as text', 'Demo data · no sound'], false);
})->with(['welcome', 'migrate', 'marketing.security']);

test('marketing homepage names Valkey as the cache sites can switch on', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Valkey, Meilisearch and RabbitMQ')
        ->assertSee('data-brand-logo="valkey"', false)
        ->assertDontSee('Redis, Meilisearch and RabbitMQ');
});
