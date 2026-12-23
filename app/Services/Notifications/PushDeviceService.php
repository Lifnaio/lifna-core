<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\PushResult;
use App\Models\PushDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/** Which browsers get a person's notifications, and which of them is asking now. */
class PushDeviceService
{
    /** Encrypted and HTTP-only, like every Laravel cookie, so the server knows the device without trusting the page. */
    public const string COOKIE = 'lifna_push_device';

    private const int COOKIE_MINUTES = 60 * 24 * 400;

    private const int MAX_PER_PERSON = 20;

    public function __construct(private readonly AttentionService $attention) {}

    /** The device making this request, if it is one of this person's. */
    public function current(Request $request, User $user): ?PushDevice
    {
        $id = $request->cookie(self::COOKIE);

        return is_string($id) && ctype_digit($id) ? PushDevice::query()->where('user_id', $user->id)->find((int) $id) : null;
    }

    /** @param  array{p256dh: string, auth: string}  $keys */
    public function register(Request $request, User $user, string $endpoint, array $keys, bool $touch): PushDevice
    {
        $previous = $this->current($request, $user);
        // Before the new device exists, so what is already outstanding isn't pushed to it all at once.
        if (! $this->reachable($user)) {
            $this->attention->silence($user);
        }

        // The endpoint belongs to the browser: if someone else signs in there and turns notifications on, it becomes theirs.
        $device = PushDevice::query()->updateOrCreate(['endpoint_hash' => hash('sha256', $endpoint)], [
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'public_key' => $keys['p256dh'],
            'auth_token' => $keys['auth'],
            'name' => self::describe((string) $request->userAgent(), $touch),
            'paused_at' => null,
            'expired_at' => null,
        ]);
        if ($previous instanceof PushDevice && ! $previous->is($device)) {
            $previous->delete();
        }

        $kept = PushDevice::query()->where('user_id', $user->id)->latest('id')->limit(self::MAX_PER_PERSON)->pluck('id');
        PushDevice::query()->where('user_id', $user->id)->whereNotIn('id', $kept)->delete();
        Cookie::queue(self::COOKIE, (string) $device->id, self::COOKIE_MINUTES);

        return $device;
    }

    public function forget(PushDevice $device): void
    {
        $device->delete();
    }

    /** Signing out stops this device at once. It is kept, so the same person signing in again picks up where they left off. */
    public function pause(Request $request, User $user): void
    {
        $this->current($request, $user)?->update(['paused_at' => now()]);
    }

    public function resume(Request $request, User $user): void
    {
        $device = $this->current($request, $user);
        if ($device?->paused_at === null) {
            return;
        }
        if (! $this->reachable($user)) {
            $this->attention->silence($user);
        }
        $device->update(['paused_at' => null]);
    }

    public function removeAll(User $user, ?PushDevice $except = null): void
    {
        PushDevice::query()->where('user_id', $user->id)->when($except, fn ($query) => $query->whereKeyNot($except?->id))->delete();
    }

    /** Applies what the push service said to the device it said it about. */
    public function record(PushDevice $device, PushResult $result): void
    {
        match ($result) {
            PushResult::Delivered => $device->update(['last_used_at' => now()]),
            // Kept for a while, so the browser can register itself again if it is still in use.
            PushResult::Expired => $device->update(['expired_at' => now()]),
            default => null,
        };
    }

    private function reachable(User $user): bool
    {
        return PushDevice::query()->where('user_id', $user->id)->reachable()->exists();
    }

    /** Only to help someone recognise the device in their list; nothing depends on it. */
    public static function describe(string $agent, bool $touch): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox') || str_contains($agent, 'FxiOS') => 'Firefox',
            str_contains($agent, 'Chrome') || str_contains($agent, 'CriOS') => 'Chrome',
            str_contains($agent, 'AppleWebKit') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad'), str_contains($agent, 'Macintosh') && $touch => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $system === null ? $browser : "{$browser} on {$system}";
    }
}
