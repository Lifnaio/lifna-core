<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingInterval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One plan a workspace has or had. Status uses Stripe's words, plus "trialing" with no Stripe id for a trial without a card.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $plan_key
 * @property int $price_pence
 * @property BillingInterval $billing_interval
 * @property string $currency
 * @property int $servers
 * @property string $status
 * @property string|null $stripe_subscription_id
 * @property string|null $stripe_price_id
 * @property string|null $stripe_coupon_id
 * @property \Illuminate\Support\Carbon|null $launch_ends_at
 * @property \Illuminate\Support\Carbon|null $trial_ends_at
 * @property \Illuminate\Support\Carbon|null $current_period_ends_at
 * @property \Illuminate\Support\Carbon|null $cancels_at
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property \Illuminate\Support\Carbon|null $past_due_since
 * @property string|null $next_plan_key
 * @property BillingInterval|null $next_billing_interval
 * @property \Illuminate\Support\Carbon|null $next_plan_at
 * @property-read Workspace $workspace
 */
class WorkspaceSubscription extends Model
{
    protected $fillable = [
        'workspace_id', 'plan_key', 'price_pence', 'billing_interval', 'currency', 'servers', 'status', 'stripe_subscription_id', 'stripe_price_id', 'stripe_coupon_id', 'launch_ends_at',
        'trial_ends_at', 'current_period_ends_at', 'cancels_at', 'ended_at', 'past_due_since', 'next_plan_key', 'next_billing_interval', 'next_plan_at',
    ];

    protected $attributes = ['billing_interval' => BillingInterval::Month->value];

    #[\Override]
    protected function casts(): array
    {
        return [
            'price_pence' => 'integer',
            'billing_interval' => BillingInterval::class,
            'next_billing_interval' => BillingInterval::class,
            'servers' => 'integer',
            'launch_ends_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'cancels_at' => 'datetime',
            'ended_at' => 'datetime',
            'past_due_since' => 'datetime',
            'next_plan_at' => 'datetime',
        ];
    }

    public function isPaid(): bool
    {
        return $this->stripe_subscription_id !== null;
    }

    /** A trial without a card ends by itself: nothing is charged and nobody has to close it. */
    public function hasEnded(): bool
    {
        return $this->ended_at !== null || (! $this->isPaid() && $this->trial_ends_at?->isPast() === true);
    }

    public function endedOn(): ?\Illuminate\Support\Carbon
    {
        return $this->ended_at ?? ($this->hasEnded() ? $this->trial_ends_at : null);
    }

    public function onLaunchPrice(): bool
    {
        return $this->launch_ends_at?->isFuture() === true && ! $this->hasEnded();
    }

    /** Whether the change booked for renewal also moves between monthly and yearly. */
    public function switchesInterval(): bool
    {
        return $this->next_billing_interval instanceof BillingInterval && $this->next_billing_interval !== $this->billing_interval;
    }

    public function onTrial(): bool
    {
        return $this->status === 'trialing' && $this->trial_ends_at?->isFuture() === true && ! $this->hasEnded();
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
