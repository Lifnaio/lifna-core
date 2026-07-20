<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\DatabaseSanitizerService;

beforeEach(function (): void {
    config()->set('lifna.sanitize.rules', [
        ['name' => 'sanitize_emails', 'sql' => 'UPDATE users SET mail = "x"'],
        ['name' => 'truncate_sessions', 'sql' => 'DELETE FROM sessions'],
        ['name' => 'truncate_watchdog', 'sql' => 'DELETE FROM watchdog'],
    ]);
});

test('resolveRules returns defaults when site has no overrides', function (): void {
    $env = Environment::factory()->create();
    $svc = app(DatabaseSanitizerService::class);

    $rules = $svc->resolveRules($env);
    expect($rules)->toHaveCount(3);
    expect(array_column($rules, 'name'))
        ->toBe(['sanitize_emails', 'truncate_sessions', 'truncate_watchdog']);
});

test('resolveRules removes disabled defaults', function (): void {
    $site = Site::factory()->create([
        'sanitize_overrides' => ['disable' => ['truncate_watchdog']],
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $rules = app(DatabaseSanitizerService::class)->resolveRules($env);
    expect(array_column($rules, 'name'))->toBe(['sanitize_emails', 'truncate_sessions']);
});

test('resolveRules appends extra rules from overrides', function (): void {
    $site = Site::factory()->create([
        'sanitize_overrides' => [
            'extra' => [
                ['name' => 'scrub_payments', 'sql' => 'UPDATE payments SET card_last4 = "0000"'],
            ],
        ],
    ]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $rules = app(DatabaseSanitizerService::class)->resolveRules($env);
    expect($rules)->toHaveCount(4);
    expect(end($rules))->toMatchArray(['name' => 'scrub_payments']);
});

test('sanitize refuses to run on production', function (): void {
    $env = Environment::factory()->create(['type' => 'production']);

    $result = app(DatabaseSanitizerService::class)->sanitize($env);
    expect($result['success'])->toBeFalse();
    expect($result['output'])->toContain('Refusing to sanitize a production environment');
});

test('sanitize on non-prod calls runSqlOnDrupalDb for each rule', function (): void {
    $env = Environment::factory()->create(['type' => 'development']);

    // The mock provisioner returns success for any SQL — we just verify the
    // sanitizer dispatches each rule and reports the applied count.
    $result = app(DatabaseSanitizerService::class)->sanitize($env);
    expect($result['success'])->toBeTrue();
    expect($result['applied'])->toBe(3);
    expect($result['skipped'])->toBe(0);
});
