<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TeamRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What Lifna bills: a person's own space, or a team. It holds the servers and one subscription for all of them.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $team_id
 * @property string|null $stripe_id
 * @property string|null $pm_type
 * @property string|null $pm_last_four
 * @property int|null $approved_servers
 * @property string|null $approved_stripe_price_id
 * @property int|null $approved_price_pence
 * @property string|null $approval_reason
 * @property int|null $approved_by_id
 * @property int|null $moving_user_id
 * @property \Illuminate\Support\Carbon|null $plan_starts_at
 * @property-read User|null $user
 * @property-read Team|null $team
 */
class Workspace extends Model
{
    protected $fillable = [
        'user_id', 'team_id', 'stripe_id', 'pm_type', 'pm_last_four',
        'approved_servers', 'approved_stripe_price_id', 'approved_price_pence', 'approval_reason', 'approved_by_id',
        'moving_user_id', 'plan_starts_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return ['approved_servers' => 'integer', 'approved_price_pence' => 'integer', 'plan_starts_at' => 'datetime'];
    }

    public static function forUser(User $user): self
    {
        return self::firstOrCreate(['user_id' => $user->id]);
    }

    public static function forTeam(Team $team): self
    {
        return self::firstOrCreate(['team_id' => $team->id]);
    }

    public static function forSite(Site $site): ?self
    {
        if ($site->team_id !== null) {
            return self::firstOrCreate(['team_id' => $site->team_id]);
        }

        return $site->user_id !== null ? self::firstOrCreate(['user_id' => $site->user_id]) : null;
    }

    public function name(): string
    {
        return $this->team->name ?? $this->user->name ?? 'Workspace';
    }

    /** What it pays with, such as "Visa ending 4242", or "Link" where there is no card number to show. */
    public function paymentMethodLabel(): ?string
    {
        if ($this->pm_type === null && $this->pm_last_four === null) {
            return null;
        }
        $type = (string) str($this->pm_type ?? 'card')->replace('_', ' ')->ucfirst();

        return $this->pm_last_four === null ? $type : "{$type} ending {$this->pm_last_four}";
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    /** @return HasMany<WorkspaceSubscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(WorkspaceSubscription::class);
    }

    /** @return HasMany<Server, $this> */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /** @return HasMany<WorkspaceBillingEvent, $this> */
    public function billingEvents(): HasMany
    {
        return $this->hasMany(WorkspaceBillingEvent::class);
    }

    /** The one that is running, or else the last one that ended. A checkout nobody finished doesn't count. */
    public function subscription(): ?WorkspaceSubscription
    {
        $all = $this->subscriptions()->whereNotIn('status', ['incomplete', 'incomplete_expired'])->latest('id')->get();

        return $all->first(fn (WorkspaceSubscription $subscription): bool => ! $subscription->hasEnded()) ?? $all->first();
    }

    /** A workspace that has bought a plan has its own card, so its servers are charged to it rather than to a person. */
    public function paysForServers(): bool
    {
        return $this->stripe_id !== null && $this->subscriptions()->whereNotNull('stripe_subscription_id')->whereNotIn('status', ['incomplete', 'incomplete_expired'])->exists();
    }

    /** The plan pays for managing servers from the month it starts, and the fee doesn't come back if the plan ends. */
    public function coversManagementIn(CarbonImmutable $month): bool
    {
        return ! config()->boolean('lifna.plans.management_fee', false)
            && $this->subscriptions()->where('created_at', '<', $month->startOfMonth()->addMonth())->whereNotIn('status', ['incomplete', 'incomplete_expired'])->exists();
    }

    public function roleOf(User $user): ?TeamRole
    {
        if ($this->team_id !== null) {
            return $this->team?->roleOf($user);
        }

        return $this->user_id === $user->id ? TeamRole::Owner : null;
    }

    /** @return Collection<int, User> the people told about payments and trials */
    public function billingContacts(): Collection
    {
        if ($this->team_id === null) {
            return User::whereKey($this->user_id)->get();
        }

        return $this->team?->members()->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])->get() ?? new Collection;
    }
}
