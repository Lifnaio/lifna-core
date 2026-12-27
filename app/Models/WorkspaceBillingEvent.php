<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a workspace's billing history. Holds no card, address or key.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $type
 * @property string $summary
 * @property int|null $user_id
 * @property string|null $reference
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class WorkspaceBillingEvent extends Model
{
    public const null UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'type', 'summary', 'user_id', 'reference'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
