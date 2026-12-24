<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Agency extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'owner_id', 'name', 'slug', 'email', 'phone', 'website', 'country',
        'stripe_id', 'payout_balance', 'discount_status', 'discount_percent', 'active',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'payout_balance' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<AgencyMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(AgencyMembership::class);
    }

    public function members()
    {
        return $this->belongsToMany(User::class, 'agency_memberships')
            ->withPivot('role')
            ->withTimestamps();
    }

    /** @return HasMany<Site, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /** @return HasMany<ClientTask, $this> */
    public function clientTasks(): HasMany
    {
        return $this->hasMany(ClientTask::class);
    }

    /** @return HasMany<AgencyPayoutLedger, $this> */
    public function payoutLedger(): HasMany
    {
        return $this->hasMany(AgencyPayoutLedger::class);
    }

    public function discountApplications()
    {
        return $this->hasMany(AgencyDiscountApplication::class);
    }

    public function activePayingSites()
    {
        return $this->sites()
            ->where('billing_status', 'active')
            ->where('status', 'active');
    }

    public function isEligibleForDiscount(): bool
    {
        return $this->activePayingSites()->count() >= 10;
    }

    public function pendingPayoutBalance(): float
    {
        return (float) $this->payoutLedger()
            ->where('type', 'markup_accrual')
            ->where('status', 'pending')
            ->sum('amount');
    }

    public function billableTeamSeatCount(): int
    {
        return $this->memberships()
            ->where('user_id', '!=', $this->owner_id)
            ->count();
    }
}
