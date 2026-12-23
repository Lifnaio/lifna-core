<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\IncidentCategory;
use App\Enums\PushResult;
use App\Models\NotificationSetting;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Notifications\AttentionService;
use App\Services\Notifications\NotificationPreferences;
use App\Services\Notifications\PushDeviceService;
use App\Services\Notifications\WebPushSender;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The server's half of lifna-ui's docs/notifications.md. */
class NotificationController extends Controller
{
    public function __construct(private readonly PushDeviceService $devices) {}

    public function state(Request $request, AttentionService $attention): JsonResponse
    {
        $user = $this->user($request);
        $device = $this->devices->current($request, $user);

        return response()->json([
            'badge' => $attention->current($user)->badge(),
            'device' => $device instanceof PushDevice ? ['expired' => $device->expired_at !== null, 'endpoint' => $device->endpoint_hash] : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(WebPushSender::configured(), 503, 'Push notifications are not set up on this installation.');
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! WebPushSender::accepts($value)) {
                    $fail('This browser uses a push service Lifna does not know.');
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_\-]+=*$/'],
            'keys.auth' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-]+=*$/'],
            'touch' => ['sometimes', 'boolean'],
        ]);

        /** @var array{endpoint: string, keys: array{p256dh: string, auth: string}} $data */
        $device = $this->devices->register($request, $this->user($request), $data['endpoint'], $data['keys'], $request->boolean('touch'));

        return response()->json(['name' => $device->name], 201);
    }

    /** This browser. */
    public function destroy(Request $request): JsonResponse
    {
        $device = $this->devices->current($request, $this->user($request));
        if ($device instanceof PushDevice) {
            $this->devices->forget($device);
        }

        return response()->json([]);
    }

    /** Any of the person's devices, from the list. */
    public function remove(Request $request, PushDevice $device): RedirectResponse
    {
        abort_unless($device->user_id === $this->user($request)->id, 404);
        $this->devices->forget($device);

        return $this->back()->with('success', "{$device->name} won't get notifications any more.");
    }

    public function test(Request $request, AttentionService $attention, WebPushSender $sender): JsonResponse
    {
        $user = $this->user($request);
        $device = $this->devices->current($request, $user);
        if (! $device instanceof PushDevice || ! $device->isReachable()) {
            return response()->json(['message' => 'Notifications are not on for this device. Turn them on first.'], 409);
        }

        // Sent while the person waits, so the answer is the push service's own.
        $result = $sender->send($device, [
            'title' => 'Test notification',
            'body' => 'Notifications from Lifna Cloud reach this device.',
            'tag' => 'test',
            'url' => route('account.show', ['tab' => 'notifications'], false),
            'badge' => $attention->current($user)->badge(),
        ], 'high');
        $this->devices->record($device, $result);

        return match ($result) {
            PushResult::Delivered => response()->json(['message' => 'Test sent. It should arrive in a few seconds.']),
            PushResult::Expired => response()->json(['message' => 'This device stopped accepting notifications. Turn them off and on again.'], 410),
            default => response()->json(['message' => 'The push service did not accept the test. Try again in a minute.'], 502),
        };
    }

    public function update(Request $request, AttentionService $attention, NotificationPreferences $preferences): RedirectResponse
    {
        $user = $this->user($request);
        $groups = array_keys($preferences->groups($user));
        $data = $request->validate([
            'categories' => ['array:' . implode(',', array_column(IncidentCategory::cases(), 'value'))],
            'categories.*' => ['boolean'],
            'groups' => ['array:' . implode(',', $groups)],
            'groups.*' => ['boolean'],
        ]);

        NotificationSetting::forUser($user)->update([
            'badge_enabled' => $request->boolean('badge_enabled'),
            'show_names' => $request->boolean('show_names'),
            'muted_categories' => array_values(array_diff(array_column(IncidentCategory::cases(), 'value'), array_keys(array_filter((array) ($data['categories'] ?? []))))),
            // With one group there is nothing to choose, so the page doesn't show or send it.
            'muted_groups' => count($groups) > 1 ? array_values(array_diff($groups, array_keys(array_filter((array) ($data['groups'] ?? []))))) : [],
        ]);
        // Switching a kind back on shows what is outstanding in the count, without announcing old news.
        $attention->silence($user);

        return $this->back()->with('success', 'Notification settings saved.');
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('account.show', ['tab' => 'notifications']);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
