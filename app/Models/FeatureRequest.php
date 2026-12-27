<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a member asked for, in their own words. Only the Lifna team and the member see it. */
class FeatureRequest extends Model
{
    public const string STATUS_NEW = 'new';

    public const string STATUS_LISTED = 'listed';

    public const string STATUS_DECLINED = 'declined';

    protected $fillable = ['user_id', 'title', 'details', 'status', 'issue_number', 'reply', 'reviewed_at'];

    protected $attributes = ['status' => self::STATUS_NEW];

    #[\Override]
    protected function casts(): array
    {
        return [
            'issue_number' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array{0: string, 1: string} */
    public function statusBadge(): array
    {
        return match ($this->status) {
            self::STATUS_LISTED => ['On the list', 'success'],
            self::STATUS_DECLINED => ['Not planned', 'neutral'],
            default => ['Waiting for Lifna', 'info'],
        };
    }
}
