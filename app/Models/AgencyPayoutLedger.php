<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencyPayoutLedger extends Model
{
    protected $table = 'agency_payout_ledger';

    protected $fillable = [
        'agency_id', 'reference', 'type', 'amount', 'description',
        'site_id', 'period', 'status', 'paid_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
