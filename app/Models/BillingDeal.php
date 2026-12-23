<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A free plan or discount an admin gave a customer, a team or a single site.
 * Rows are never deleted, so the table doubles as the audit trail.
 *
 * @property int $id
 * @property string $dealable_type
 * @property int $dealable_id
 * @property string $kind
 * @property string|null $percent_off
 * @property int|null $amount_off_pence
 * @property int|null $price_pence
 * @property string $reason
 * @property int|null $created_by_id
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property int|null $ended_by_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read User|Team|Site|null $dealable
 * @property-read User|null $createdBy
 * @property-read User|null $endedBy
 */
class BillingDeal extends Model
{
    public const string KIND_FREE = 'free';

    public const string KIND_PERCENT = 'percent';

    public const string KIND_FIXED = 'fixed';

    public const string KIND_PRICE = 'price';

    public const array KINDS = [self::KIND_FREE, self::KIND_PERCENT, self::KIND_FIXED, self::KIND_PRICE];

    protected $fillable = [
        'kind', 'percent_off', 'amount_off_pence', 'price_pence', 'reason', 'created_by_id', 'ends_at', 'ended_at', 'ended_by_id',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'percent_off' => 'decimal:2',
            'amount_off_pence' => 'integer',
            'price_pence' => 'integer',
            'ends_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function dealable(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at')
            ->where(fn (Builder $inner) => $inner->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    public function isFree(): bool
    {
        return $this->kind === self::KIND_FREE;
    }

    /**
     * How much comes off one site's monthly price, never more than the price itself.
     */
    public function discountPence(int $pricePence): int
    {
        $off = match ($this->kind) {
            self::KIND_FREE => $pricePence,
            self::KIND_PERCENT => (int) round($pricePence * (float) $this->percent_off / 100),
            self::KIND_FIXED => (int) $this->amount_off_pence,
            self::KIND_PRICE => $pricePence - ($this->price_pence ?? $pricePence),
            default => 0,
        };

        return max(0, min($pricePence, $off));
    }

    public function label(): string
    {
        return match ($this->kind) {
            self::KIND_FREE => 'Free plan',
            self::KIND_PERCENT => rtrim(rtrim(number_format((float) $this->percent_off, 2), '0'), '.') . '% off',
            self::KIND_FIXED => '£' . number_format((int) $this->amount_off_pence / 100, 2) . ' off per site each month',
            self::KIND_PRICE => '£' . number_format((int) $this->price_pence / 100, 2) . ' per site each month',
            default => 'Discount',
        };
    }

    public function durationLabel(): string
    {
        return $this->ends_at === null ? 'No end date' : 'Until ' . $this->ends_at->format('j M Y');
    }

    public function targetType(): string
    {
        return match (true) {
            $this->dealable instanceof Site => 'site',
            $this->dealable instanceof Team => 'team',
            $this->dealable instanceof User => 'customer',
            default => 'unknown',
        };
    }

    public function targetName(): string
    {
        $target = $this->dealable;

        return match (true) {
            $target instanceof Site, $target instanceof Team => (string) $target->name,
            $target instanceof User => (string) $target->email,
            default => 'Deleted',
        };
    }
}
