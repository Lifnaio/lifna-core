<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencyDiscountApplication extends Model
{
    protected $fillable = [
        'agency_id', 'submitted_by', 'notes', 'active_site_count',
        'status', 'admin_notes', 'reviewed_by', 'reviewed_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function submittedBy()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
