<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Agency;
use App\Models\PushDevice;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;

class NotificationPreferences
{
    public function __construct(private readonly PushDeviceService $devices, private readonly AttentionService $attention) {}

    /** @return array{configured: bool, current: ?PushDevice, devices: list<array{name: string, detail: string, current: bool, icon: string, action: string}>, attention: Attention, groups: array<string, string>} */
    public function page(Request $request, User $user): array
    {
        $current = $this->devices->current($request, $user);

        return [
            'configured' => WebPushSender::configured(),
            'current' => $current,
            'devices' => array_values(PushDevice::query()->where('user_id', $user->id)->latest('id')->get()->map(fn (PushDevice $device): array => [
                'name' => $device->name,
                'detail' => match (true) {
                    $device->expired_at !== null => 'Stopped accepting notifications',
                    $device->paused_at !== null => 'Paused while signed out',
                    default => $device->last_used_at === null ? 'Added ' . $device->created_at->diffForHumans() : 'Last notified ' . $device->last_used_at->diffForHumans(),
                },
                'current' => $device->is($current),
                'icon' => preg_match('/iPhone|Android/', $device->name) ? 'lucide:smartphone' : (str_contains($device->name, 'iPad') ? 'lucide:tablet' : 'lucide:monitor'),
                'action' => route('notifications.devices.remove', $device),
            ])->all()),
            'attention' => $this->attention->current($user),
            'groups' => $this->groups($user),
        ];
    }

    /**
     * Where a person's incidents can come from, keyed as Incident::$group.
     *
     * @return array<string, string>
     */
    public function groups(User $user): array
    {
        $groups = ['personal' => 'Your own sites and servers'];
        foreach ($user->teams()->orderBy('teams.name')->get() as $team) {
            if ($team instanceof Team && $team->roleOf($user)?->canChangeSites()) {
                $groups["team-{$team->id}"] = $team->name;
            }
        }

        $agencies = Agency::query()->where('owner_id', $user->id)
            ->orWhereIn('id', $user->agencyMemberships()->whereIn('role', ['owner', 'admin'])->pluck('agency_id'))
            ->orderBy('name')->get(['id', 'name']);
        foreach ($agencies as $agency) {
            $groups["agency-{$agency->id}"] = "{$agency->name} clients";
        }

        return $groups;
    }
}
