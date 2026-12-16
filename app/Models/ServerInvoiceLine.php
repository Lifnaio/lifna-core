<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One billing period of one server on an invoice. The cost, rate and terms are copied so the line
 * still reads the same after the server is resized, deleted, or the customer's terms change.
 *
 * @property int $id
 * @property int $server_invoice_id
 * @property int|null $server_id
 * @property string $server_name
 * @property string|null $server_type
 * @property \Illuminate\Support\Carbon $starts_on
 * @property \Illuminate\Support\Carbon $ends_on
 * @property int $days_billed
 * @property int $days_in_month
 * @property int $monthly_cost_minor
 * @property string $cost_currency
 * @property string $exchange_rate
 * @property \Illuminate\Support\Carbon|null $exchange_rate_date
 * @property bool $cost_passed_through
 * @property int $server_cost_pence
 * @property string $management_percent
 * @property int $management_minimum_pence
 * @property int $management_fee_pence
 * @property bool $minimum_applied
 * @property int|null $cover_partner_cost_pence
 * @property string|null $cover_margin_percent
 * @property int $cover_pence
 * @property int $total_pence
 */
class ServerInvoiceLine extends Model
{
    protected $fillable = [
        'server_invoice_id', 'server_id', 'server_name', 'server_type', 'starts_on', 'ends_on', 'days_billed',
        'days_in_month', 'monthly_cost_minor', 'cost_currency', 'exchange_rate', 'exchange_rate_date',
        'cost_passed_through', 'server_cost_pence', 'management_percent', 'management_minimum_pence',
        'management_fee_pence', 'minimum_applied', 'cover_partner_cost_pence', 'cover_margin_percent',
        'cover_pence', 'total_pence',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'exchange_rate_date' => 'date',
            'cost_passed_through' => 'boolean',
            'minimum_applied' => 'boolean',
        ];
    }

    /** @return BelongsTo<ServerInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ServerInvoice::class, 'server_invoice_id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
