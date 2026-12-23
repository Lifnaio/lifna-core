<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;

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

test('marketing homepage renders Lifna positioning and interest CTA', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Managed Drupal hosting that keeps itself up to date.')
        ->assertSee('Register interest')
        ->assertSee('Preview environments')
        ->assertSee('£25 a site a month', false);
});

test('marketing homepage lists New Relic and Blackfire as planned', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('id="roadmap"', false)
        ->assertSee('data-status="planned"', false)
        ->assertSeeInOrder(['Coming next for performance', 'New Relic', 'Blackfire']);
});

test('marketing homepage links to sign in, the migration guide and the rest of Lifna', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('href="' . route('login') . '"', false)
        ->assertSee('href="' . route('migrate') . '"', false)
        ->assertSee('href="' . route('pricing') . '"', false)
        ->assertSee('href="https://lifna.io/security-updates/"', false)
        ->assertSee('href="https://pilot.lifna.io"', false)
        ->assertSee('Workers and scheduled jobs')
        ->assertSee('brew install lifnaio/tap/lifna');
});

// The security walkthrough must describe what PreparePilotSecurityUpdateJob does today, not the planned default.
test('marketing homepage is honest about automatic security merges', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Today it merges on GitHub only when checks pass')
        ->assertSee('In development');
});

test('logged in users visiting marketing homepage are sent to their sites', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('welcome'))
        ->assertRedirect(route('sites.index'));
});

test('pricing page shows the prices billing uses', function (): void {
    config()->set('lifna.base_price_pence', 3000);
    config()->set('lifna.meilisearch.price_pence', 1200);

    $this->get(route('pricing'))
        ->assertOk()
        ->assertSee('£30')
        ->assertSee('£12 / site / month')
        ->assertSee(config('lifna.free_trial_days') . '-day free trial')
        ->assertSee('Self-hosted Lifna Core')
        ->assertSee('planned');
});

test('migration page walks through moving a site', function (): void {
    $this->get(route('migrate'))
        ->assertOk()
        ->assertSee('Move your Drupal site in four steps.')
        ->assertSee('ddev push lifna')
        ->assertSee('href="' . route('docs.setting-up-a-site') . '"', false)
        ->assertSee('Register interest');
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
]);

test('security contact file is published', function (): void {
    $this->get(route('security.txt'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Contact: mailto:' . config('lifna.legal.security_email'));
});

test('public setup guide explains site and Git onboarding', function (): void {
    $this->get(route('docs.index'))
        ->assertOk()
        ->assertSee('Lifna Developer Center')
        ->assertSee('Supported runtimes')
        ->assertSee('Run locally first')
        ->assertSee('Git imports')
        ->assertSee(route('docs.php'), false)
        ->assertSee('Email delivery')
        ->assertSee('Deploy with Git');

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
        ->assertSee('Email DNS')
        ->assertSee('Verify email')
        ->assertSee('Symfony Mailer')
        ->assertSee('Webform PHP mailer')
        ->assertSee('Default PHP Mailer')
        ->assertSee('SPF, DKIM, and DMARC')
        ->assertSee('Mailpit')
        ->assertSee('Launch checklist')
        ->assertSee('Go live');
});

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
        ->assertSee('Site settings')
        ->assertSee('Runtime')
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
