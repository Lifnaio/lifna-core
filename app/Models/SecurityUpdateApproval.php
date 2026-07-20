<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityUpdateApproval extends Model
{
    protected $fillable = [
        'security_update_run_id', 'reviewed_by', 'decision', 'notes', 'decided_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    public function run()
    {
        return $this->belongsTo(SecurityUpdateRun::class, 'security_update_run_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
