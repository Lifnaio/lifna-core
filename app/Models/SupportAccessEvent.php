<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a Lifna administrator opened or changed on a customer's site, shown to that customer.
 *
 * @property int $id
 * @property int $support_access_grant_id
 * @property int $site_id
 * @property int|null $user_id
 * @property string $description
 * @property bool $is_change
 * @property int $times
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read User|null $user
 */
class SupportAccessEvent extends Model
{
    protected $fillable = ['support_access_grant_id', 'site_id', 'user_id', 'description', 'is_change', 'times'];

    #[\Override]
    protected function casts(): array
    {
        return ['is_change' => 'boolean', 'times' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
