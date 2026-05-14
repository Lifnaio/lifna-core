<?php

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;

test('production example uses Mailgun SMTP for app and tenant email', function () {
    $env = file_get_contents(base_path('.env.production.example'));

    expect($env)
        ->toContain('MAIL_MAILER=smtp')
        ->toContain('MAIL_SCHEME=smtp')
        ->toContain('MAIL_HOST=smtp.eu.mailgun.org')
        ->toContain('MAIL_USERNAME=postmaster@mg.lifna.io')
        ->toContain('MAILGUN_DOMAIN=mg.lifna.io')
        ->toContain('MAILGUN_ENDPOINT=api.eu.mailgun.net')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=smtp.eu.mailgun.org')
        ->toContain('LIFNA_SMTP_USERNAME=postmaster@mg.lifna.io')
        ->not->toContain('POSTMARK_TOKEN=');
});

test('local examples keep email inside the MailHog compatible inbox', function () {
    $env = file_get_contents(base_path('.env.example'));
    $ddev = file_get_contents(base_path('.ddev/config.yaml'));

    expect($env)
        ->toContain('MAIL_HOST=127.0.0.1')
        ->toContain('MAIL_SCHEME=null')
        ->toContain('MAIL_PORT=1025')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=host.docker.internal')
        ->toContain('LIFNA_SMTP_PORT=1025');

    expect($ddev)
        ->toContain('MailHog-compatible')
        ->toContain('MAIL_HOST=127.0.0.1')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=host.docker.internal');
});

test('mail config is explicit and platform relay no longer defaults to Postmark', function () {
    expect(config('mail.mailers.smtp.transport'))->toBe('smtp');
    expect(config('mail.markdown.theme'))->toBe('lifna');
    expect(config('services.mailgun.endpoint'))->toBe('api.eu.mailgun.net');
    expect(config('lifna.platform_smtp.host'))->not->toBe('smtp.postmarkapp.com');
});

test('notification mail renders with the Lifna branded markdown template', function () {
    config()->set('app.name', 'Lifna');
    config()->set('app.url', 'https://app.lifna.io');
    config()->set('mail.markdown.theme', 'lifna');

    app()->forgetInstance(Markdown::class);

    $html = (string) (new MailMessage)
        ->subject('[Lifna] Test notification')
        ->greeting('Hi Chris,')
        ->line('A deployment needs your attention.')
        ->action('View deployment', 'https://app.lifna.io/sites/demo/deployments/1')
        ->line('The logs are ready for you.')
        ->render();

    expect($html)
        ->toContain('<h1')
        ->toContain('brand-wordmark')
        ->toContain('Lifna')
        ->toContain('The Lifna team')
        ->toContain('keeps Drupal hosting calm')
        ->toContain('View deployment')
        ->toContain('#6d28d9');
});
