<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function memberships()
    {
        return $this->hasMany(AgencyMembership::class);
    }

    public function members()
    {
        return $this->belongsToMany(User::class, 'agency_memberships')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function sites()
    {
        return $this->hasMany(Site::class);
    }

    /** @return HasMany<ClientTask, $this> */
    public function clientTasks(): HasMany
    {
        return $this->hasMany(ClientTask::class);
    }

    public function payoutLedger()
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
