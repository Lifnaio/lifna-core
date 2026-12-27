<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\ServerOrderedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * What happens once a customer has ordered a server: it is created straight away when their card is on file and the cost is
 * within the limit an operator set, and otherwise waits for an admin. Admins are told either way.
 */
class ServerOrderService
{
    public function __construct(private readonly PodHostService $hosts) {}

    /** Returns whether the server is being created now. */
    public function placed(Server $server, ?Workspace $workspace): bool
    {
        $waitsBecause = $this->waitsBecause($server, $workspace);
        if ($waitsBecause === null) {
            try {
                $this->hosts->approve($server);
            } catch (\Throwable $e) {
                report($e);
                $waitsBecause = 'It could not be created automatically: ' . $e->getMessage();
            }
        }
        Notification::send(User::administrators(), new ServerOrderedNotification($server, $waitsBecause));

        return $waitsBecause === null;
    }

    /** Why an admin has to confirm this order, or null when it can be created now. */
    public function waitsBecause(Server $server, ?Workspace $workspace): ?string
    {
        $limit = config()->integer('lifna.dedicated.auto_create_limit_pence', 0);
        if ($limit <= 0) {
            return 'Every order is confirmed by hand on this install.';
        }
        // Lifna pays the provider from day one and charges the customer on the 1st, on a trial too, so a card has to be on file.
        $subscription = $workspace?->subscription();
        if (! $subscription instanceof WorkspaceSubscription || ! $subscription->isPaid() || ! in_array($subscription->status, ['active', 'trialing'], true) || $subscription->hasEnded()) {
            return 'The workspace has no plan or trial with a card on file.';
        }
        $monthly = (int) $workspace->servers()->where('provider', '!=', 'manual')->whereNull('revoked_at')->where('status', '!=', 'revoked')->sum('monthly_price_pence');

        return $monthly > $limit
            ? 'Its servers would cost £' . number_format($monthly / 100, 2) . ' a month, over the £' . number_format($limit / 100, 2) . ' limit for automatic orders.'
            : null;
    }
}
