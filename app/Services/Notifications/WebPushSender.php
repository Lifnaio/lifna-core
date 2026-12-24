<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\PushResult;
use App\Models\PushDevice;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/** Encrypts and sends one message to one device, signed with this installation's VAPID keys. */
class WebPushSender
{
    /** @param  array<string, mixed>  $clientOptions  extra Guzzle options, for tests */
    public function __construct(private readonly array $clientOptions = []) {}

    public static function configured(): bool
    {
        return filled(config('lifna.push.public_key')) && filled(config('lifna.push.private_key')) && filled(config('lifna.push.subject'));
    }

    /** Browsers supply these addresses and this server calls them, so only the known push services are accepted. */
    public static function accepts(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        foreach (config()->array('lifna.push.hosts') as $allowed) {
            if (is_string($allowed) && ($host === $allowed || (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1))))) {
                return true;
            }
        }

        return false;
    }

    /** @param  array{title: string, body: string, tag: string, url: string, badge: array{stream: string, version: int, count: int}}  $message */
    public function send(PushDevice $device, array $message, string $urgency = 'normal'): PushResult
    {
        if (! self::configured() || ! self::accepts($device->endpoint)) {
            return PushResult::Rejected;
        }

        try {
            // Without GMP or BCMath the library only runs slower, but Laravel would turn its notice about that into an exception.
            $push = @new WebPush(
                ['VAPID' => ['subject' => config('lifna.push.subject'), 'publicKey' => config('lifna.push.public_key'), 'privateKey' => config('lifna.push.private_key')]],
                // Half a day: news of an incident is worth waking up to, not coming back from holiday to.
                ['TTL' => 43200, 'urgency' => $urgency],
                10,
                ['allow_redirects' => false] + $this->clientOptions,
            );
            $report = $push->sendOneNotification(
                Subscription::create(['endpoint' => $device->endpoint, 'publicKey' => $device->public_key, 'authToken' => $device->auth_token, 'contentEncoding' => 'aes128gcm']),
                json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
        } catch (Throwable $e) {
            // Keys that can't be read, or a subscription whose own keys are damaged. The endpoint never goes in a log.
            Log::warning('Push notification could not be prepared', ['device_id' => $device->id, 'error' => $e::class]);

            return PushResult::Rejected;
        }

        $status = $report->getResponse()?->getStatusCode();
        // The library also calls an unfollowed redirect a success.
        if ($report->isSuccess() && $status !== null && $status < 300) {
            return PushResult::Delivered;
        }
        if ($report->isSubscriptionExpired()) {
            return PushResult::Expired;
        }

        if ($status === null || $status === 429 || $status >= 500) {
            return PushResult::Retry;
        }
        Log::warning('Push service refused a notification', ['device_id' => $device->id, 'host' => parse_url($device->endpoint, PHP_URL_HOST), 'status' => $status]);

        return PushResult::Rejected;
    }
}
