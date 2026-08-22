<?php

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;

test('production example uses Resend SMTP for app and tenant email', function (): void {
    $env = file_get_contents(base_path('.env.production.example'));

    expect($env)
        ->toContain('MAIL_MAILER=smtp')
        ->toContain('MAIL_SCHEME=smtps')
        ->toContain('MAIL_HOST=smtp.resend.com')
        ->toContain('MAIL_PORT=465')
        ->toContain('MAIL_USERNAME=resend')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=smtp.resend.com')
        ->toContain('LIFNA_SMTP_PORT=465')
        ->toContain('LIFNA_SMTP_USERNAME=resend')
        ->toContain('LIFNA_SMTP_ENCRYPTION=ssl')
        ->toContain('LIFNA_RESEND_API_KEY=')
        ->toContain('LIFNA_RESEND_BASE_URL=https://api.resend.com')
        ->not->toContain('MAILGUN_')
        ->not->toContain('POSTMARK_TOKEN=');
});

test('local examples keep email inside the MailHog compatible inbox', function (): void {
    $env = file_get_contents(base_path('.env.example'));
    $ddev = file_get_contents(base_path('.ddev/config.yaml'));

    expect($env)
        ->toContain('MAIL_HOST=127.0.0.1')
        ->toContain('MAIL_SCHEME=null')
        ->toContain('MAIL_PORT=1025')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=host.docker.internal')
        ->toContain('LIFNA_SMTP_PORT=1025')
        ->toContain('LIFNA_RESEND_API_KEY=')
        ->not->toContain('MAILGUN_');

    expect($ddev)
        ->toContain('MailHog-compatible')
        ->toContain('MAIL_HOST=127.0.0.1')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=host.docker.internal')
        ->toContain('LIFNA_SMTP_USERNAME=')
        ->toContain('LIFNA_SMTP_PASSWORD=')
        ->toContain('LIFNA_RESEND_API_KEY=')
        ->not->toContain('MAILGUN_');
});

test('mail config is explicit and platform relay defaults to Resend SMTP', function (): void {
    $lifnaConfig = file_get_contents(config_path('lifna.php'));

    expect(config('mail.mailers.smtp.transport'))->toBe('smtp');
    expect(config('mail.markdown.theme'))->toBe('lifna');
    expect(config('services.mailgun'))->toBeNull();
    expect($lifnaConfig)
        ->toContain("'host' => env('LIFNA_SMTP_HOST', 'smtp.resend.com')")
        ->toContain("'port' => (int) env('LIFNA_SMTP_PORT', 465)")
        ->toContain("'username' => env('LIFNA_SMTP_USERNAME', 'resend')")
        ->toContain("'password' => env('LIFNA_SMTP_PASSWORD') ?: env('MAIL_PASSWORD')")
        ->toContain("'encryption' => env('LIFNA_SMTP_ENCRYPTION', 'ssl')")
        ->toContain("'api_key' => env('LIFNA_RESEND_API_KEY') ?: env('LIFNA_SMTP_PASSWORD') ?: env('MAIL_PASSWORD')");
});

test('notification mail renders with the Lifna branded markdown template', function (): void {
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
