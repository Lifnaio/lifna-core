<?php

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Symfony\Component\Process\Process;

test('production example uses Resend SMTP for app and tenant email', function (): void {
    $env = file_get_contents(base_path('.env.production.example'));

    expect($env)
        ->toContain('MAIL_MAILER=smtp')
        ->toContain('MAIL_SCHEME=null')
        ->toContain('MAIL_HOST=smtp.resend.com')
        ->toContain('MAIL_PORT=587')
        ->toContain('MAIL_USERNAME=resend')
        ->toContain('MAIL_MARKDOWN_THEME=lifna')
        ->toContain('LIFNA_SMTP_HOST=smtp.resend.com')
        ->toContain('LIFNA_SMTP_PORT=2587')
        ->toContain('LIFNA_SMTP_USERNAME=resend')
        ->toContain('LIFNA_SMTP_ENCRYPTION=tls')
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
        ->toContain("'port' => (int) env('LIFNA_SMTP_PORT', 2587)")
        ->toContain("'username' => env('LIFNA_SMTP_USERNAME', 'resend')")
        ->toContain("'password' => env('LIFNA_SMTP_PASSWORD') ?: env('RESEND_API_KEY') ?: env('MAIL_PASSWORD')")
        ->toContain("'encryption' => env('LIFNA_SMTP_ENCRYPTION', 'tls')")
        ->toContain("'api_key' => env('LIFNA_RESEND_API_KEY') ?: env('RESEND_API_KEY') ?: env('LIFNA_SMTP_PASSWORD') ?: env('MAIL_PASSWORD')");
});

test('Laravel Cloud Resend integration variables drive app mail and the tenant relay', function (): void {
    $services = require config_path('services.php');
    $mail = require config_path('mail.php');
    $lifnaConfig = file_get_contents(config_path('lifna.php'));

    expect($mail['mailers']['resend']['transport'])->toBe('resend')
        ->and(array_key_exists('key', $services['resend']))->toBeTrue()
        ->and(file_get_contents(config_path('services.php')))->toContain("env('RESEND_API_KEY')")
        ->and(class_exists(Resend::class))->toBeTrue()
        ->and(file_get_contents(base_path('.env.production.example')))->toContain('RESEND_API_KEY=')
        ->and(file_get_contents(base_path('.env.example')))->toContain('RESEND_API_KEY=')
        ->and(file_get_contents(base_path('.ddev/config.yaml')))->toContain('- RESEND_API_KEY=');
});

test('production env sync migrates old Resend SMTP defaults to STARTTLS', function (): void {
    $example = tempnam(sys_get_temp_dir(), 'lifna-env-example-');
    $target = tempnam(sys_get_temp_dir(), 'lifna-env-target-');

    file_put_contents($example, "MAIL_HOST=smtp.resend.com\nLIFNA_SMTP_HOST=smtp.resend.com\n");
    file_put_contents($target, implode("\n", [
        'MAIL_SCHEME=smtps',
        'MAIL_HOST=smtp.resend.com',
        'MAIL_PORT=465',
        'MAIL_ENCRYPTION=ssl',
        'LIFNA_SMTP_HOST=smtp.resend.com',
        'LIFNA_SMTP_PORT=465',
        'LIFNA_SMTP_ENCRYPTION=ssl',
        '',
    ]));

    try {
        $process = new Process(['bash', base_path('scripts/sync-env-defaults.sh'), $example, $target]);
        $process->mustRun();

        expect(file_get_contents($target))
            ->toContain('MAIL_SCHEME=null')
            ->toContain('MAIL_PORT=587')
            ->toContain('MAIL_ENCRYPTION=tls')
            ->toContain('LIFNA_SMTP_PORT=2587')
            ->toContain('LIFNA_SMTP_ENCRYPTION=tls');
    } finally {
        @unlink($example);
        @unlink($target);
    }
});

test('production env sync moves the Resend tenant relay off port 587 so Pods can send', function (): void {
    $example = tempnam(sys_get_temp_dir(), 'lifna-env-example-');
    $target = tempnam(sys_get_temp_dir(), 'lifna-env-target-');

    file_put_contents($example, "LIFNA_SMTP_HOST=smtp.resend.com\n");
    file_put_contents($target, implode("\n", [
        'MAIL_HOST=smtp.resend.com',
        'MAIL_PORT=587',
        'LIFNA_SMTP_HOST=smtp.resend.com',
        'LIFNA_SMTP_PORT=587',
        'LIFNA_SMTP_ENCRYPTION=tls',
        '',
    ]));

    try {
        $process = new Process(['bash', base_path('scripts/sync-env-defaults.sh'), $example, $target]);
        $process->mustRun();

        expect(file_get_contents($target))
            ->toContain('MAIL_PORT=587')
            ->toContain('LIFNA_SMTP_PORT=2587')
            ->not->toContain('LIFNA_SMTP_PORT=587')
            ->toContain('LIFNA_SMTP_ENCRYPTION=tls');
    } finally {
        @unlink($example);
        @unlink($target);
    }
});

test('production env sync leaves custom SMTP defaults untouched', function (): void {
    $example = tempnam(sys_get_temp_dir(), 'lifna-env-example-');
    $target = tempnam(sys_get_temp_dir(), 'lifna-env-target-');

    file_put_contents($example, "MAIL_HOST=smtp.resend.com\nLIFNA_SMTP_HOST=smtp.resend.com\n");
    file_put_contents($target, implode("\n", [
        'MAIL_SCHEME=smtps',
        'MAIL_HOST=smtp.example.com',
        'MAIL_PORT=465',
        'MAIL_ENCRYPTION=ssl',
        'LIFNA_SMTP_HOST=smtp.example.com',
        'LIFNA_SMTP_PORT=465',
        'LIFNA_SMTP_ENCRYPTION=ssl',
        '',
    ]));

    try {
        $process = new Process(['bash', base_path('scripts/sync-env-defaults.sh'), $example, $target]);
        $process->mustRun();

        expect(file_get_contents($target))
            ->toContain('MAIL_SCHEME=smtps')
            ->toContain('MAIL_PORT=465')
            ->toContain('MAIL_ENCRYPTION=ssl')
            ->toContain('LIFNA_SMTP_PORT=465')
            ->toContain('LIFNA_SMTP_ENCRYPTION=ssl');
    } finally {
        @unlink($example);
        @unlink($target);
    }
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
        ->toContain(asset('images/lifna-icon-512.png'))
        ->not->toContain('brand-eye')
        ->toContain('Lifna')
        ->toContain('The Lifna team')
        ->toContain('keeps Drupal hosting calm')
        ->toContain('View deployment')
        ->toContain('#6d28d9');
});
