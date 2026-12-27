<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A stretch of time a server was billed at one price, closed whenever its cost, size or cover changes.
 *
 * @property int $id
 * @property int|null $server_id
 * @property int $user_id
 * @property int|null $workspace_id
 * @property string $server_name
 * @property \Illuminate\Support\Carbon $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property int $monthly_cost_minor
 * @property string $cost_currency
 * @property string|null $server_type
 * @property bool $cost_passed_through
 * @property bool $cover_enabled
 * @property int|null $cover_partner_cost_pence
 */
class ServerBillingPeriod extends Model
{
    protected $fillable = [
        'server_id', 'user_id', 'workspace_id', 'server_name', 'starts_at', 'ends_at', 'monthly_cost_minor', 'cost_currency', 'server_type',
        'cost_passed_through', 'cover_enabled', 'cover_partner_cost_pence',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cost_passed_through' => 'boolean',
            'cover_enabled' => 'boolean',
            'user_id' => 'integer',
            'workspace_id' => 'integer',
            'monthly_cost_minor' => 'integer',
            'cover_partner_cost_pence' => 'integer',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
