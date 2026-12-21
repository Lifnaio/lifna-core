<?php

use App\Services\LogRedactor;

test('redacts Stripe secret keys (live + test)', function (): void {
    $r = new LogRedactor;
    expect($r->redact('export STRIPE=sk_live_AbCdEfGh1234567890XYZ'))
        ->toContain('[REDACTED:stripe_secret]')
        ->not->toContain('AbCdEfGh1234567890XYZ');
    expect($r->redact('sk_test_AbCdEfGh1234567890XYZ in log'))
        ->toContain('[REDACTED:stripe_secret]');
});

test('redacts GitHub PATs', function (): void {
    $out = (new LogRedactor)->redact('git push https://ghp_abcdefghijklmnopqrstuvwxyz1234567890@github.com/x/y');
    expect($out)->toContain('[REDACTED:github_pat]');
});

test('redacts AWS access keys + Slack tokens + JWTs', function (): void {
    $r = new LogRedactor;
    expect($r->redact('AKIAABCDEFGHIJKLMNOP'))->toContain('[REDACTED:aws_access_key]');
    expect($r->redact('xoxb-1234-abcdefghijk'))->toContain('[REDACTED:slack_bot]');
    expect($r->redact('eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.SflKxwRJSMeKKF2QT4fwpMeJf36'))
        ->toContain('[REDACTED:jwt]');
});

test('inline password preserves the flag and only redacts the value', function (): void {
    $out = (new LogRedactor)->redact('mysql --password=hunter2 db');
    expect($out)->toContain('--password=')
        ->and($out)->toContain('[REDACTED:inline_password]')
        ->and($out)->not->toContain('hunter2');
});

test('env-style assignment redacts the value', function (): void {
    $out = (new LogRedactor)->redact('DB_PASSWORD=correcthorsebatterystaple in deploy');
    expect($out)->toContain('DB_PASSWORD=')
        ->and($out)->toContain('[REDACTED:env_assignment_secret]')
        ->and($out)->not->toContain('correcthorsebatterystaple');
});

test('high-entropy fallback redacts long opaque strings', function (): void {
    $opaque = str_repeat('aB3cD4eF5gH6iJ7kL8mN9oP0qR', 2);  // 50+ chars, mixed
    $out = (new LogRedactor)->redact("token: {$opaque}");
    expect($out)->toContain('[REDACTED:high_entropy]');
});

test('passes through ordinary log text unchanged', function (): void {
    $line = '[2026-04-27 10:00:00] INFO: Deploy completed in 12s';
    expect((new LogRedactor)->redact($line))->toBe($line);
});

test('custom pattern set replaces defaults', function (): void {
    $r = new LogRedactor([
        ['name' => 'only_password', 'pattern' => '/PASSWORD=\S+/'],
    ]);
    expect($r->redact('PASSWORD=foo and sk_live_realsecret123456'))
        ->toContain('[REDACTED:only_password]')
        ->and($r->redact('sk_live_realsecret123456')) // not matched by custom set
        ->toContain('sk_live_realsecret123456');
});

test('web server log redaction keeps long URL paths but blanks secrets in them', function (): void {
    $line = '1.2.3.4 - - "GET /sites/default/files/styles/large/public/2026-12/very-long-image-name-for-a-page.jpg HTTP/1.1" 200';
    $reset = '"GET /user/reset/1/1700000000/abcDEF_123-xyz/login?token=s3cret&page=2 HTTP/1.1"';
    $redactor = LogRedactor::forWebServerLogs();

    expect($redactor->redact($line))->toBe($line)
        ->and($redactor->redact($reset))
        ->toContain('/user/reset/1/1700000000/[REDACTED:one_time_login]')
        ->toContain('?token=[REDACTED:url_secret]')
        ->toContain('&page=2')
        ->not->toContain('abcDEF_123-xyz')
        ->not->toContain('s3cret');
});
