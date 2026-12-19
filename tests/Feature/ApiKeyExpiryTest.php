<?php

use App\Models\User;
use App\Notifications\ApiKeyExpiringNotification;
use App\Services\ApiKeyExpiryService;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
    $this->travelTo(now()->setDate(2026, 12, 19)->setTime(8, 0));
    Notification::fake();
});

test('admins are emailed 30, 7 and 1 days before the Bunny key expires', function (int $daysLeft): void {
    config(['lifna.bunny.api_key_expires_at' => now()->addDays($daysLeft)->format('Y-m-d')]);

    expect(app(ApiKeyExpiryService::class)->checkAll())->toBe(1);

    Notification::assertSentTo($this->admin, ApiKeyExpiringNotification::class, function (ApiKeyExpiringNotification $n) use ($daysLeft): bool {
        return $n->variable === 'LIFNA_BUNNY_API_KEY' && $n->daysLeft === $daysLeft;
    });
})->with([30, 7, 1]);

test('no email is sent on other days or without an expiry date', function (?string $expiresAt): void {
    config(['lifna.bunny.api_key_expires_at' => $expiresAt]);

    expect(app(ApiKeyExpiryService::class)->checkAll())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'in 29 days' => fn () => now()->addDays(29)->format('Y-m-d'),
    'in a year' => fn () => now()->addYear()->format('Y-m-d'),
    'not set' => null,
    'not a date' => 'next year',
]);

test('admins are emailed every day once the key has expired', function (): void {
    config(['lifna.bunny.api_key_expires_at' => now()->subDays(2)->format('Y-m-d')]);

    app(ApiKeyExpiryService::class)->checkAll();

    Notification::assertSentTo($this->admin, ApiKeyExpiringNotification::class, fn (ApiKeyExpiringNotification $n): bool => $n->daysLeft === -2);
});

test('the reminder email says when the key expires and what to update', function (): void {
    $mail = (new ApiKeyExpiringNotification('LIFNA_BUNNY_API_KEY', 'Pod DNS records and the Bunny CDN', now()->addDays(30)->toImmutable()->startOfDay(), 30))
        ->toMail($this->admin);

    expect($mail->subject)->toBe('[Lifna] LIFNA_BUNNY_API_KEY expires in 30 days, on 18 January 2027')
        ->and(implode(' ', $mail->introLines))->toContain('LIFNA_BUNNY_API_KEY_EXPIRES_AT')
        ->and($mail->level)->toBe('info');
});

test('the expiry check is scheduled daily', function (): void {
    $this->artisan('schedule:list')->expectsOutputToContain('lifna:check-api-key-expiry');
});
