<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One customer's monthly bill for their dedicated servers, charged in arrears. With a workspace, that workspace's card pays.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $workspace_id
 * @property \Illuminate\Support\Carbon $period_start
 * @property \Illuminate\Support\Carbon $period_end
 * @property int $server_cost_pence
 * @property int $management_fee_pence
 * @property int $cover_pence
 * @property int $subtotal_pence
 * @property string $vat_percent
 * @property int $vat_pence
 * @property int $total_pence
 * @property string|null $stripe_invoice_id
 * @property string $status
 */
class ServerInvoice extends Model
{
    protected $fillable = [
        'user_id', 'workspace_id', 'period_start', 'period_end', 'server_cost_pence', 'management_fee_pence', 'cover_pence',
        'subtotal_pence', 'vat_percent', 'vat_pence', 'total_pence', 'stripe_invoice_id', 'status',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return HasMany<ServerInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ServerInvoiceLine::class);
    }
}
