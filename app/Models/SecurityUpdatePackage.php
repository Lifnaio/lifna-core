<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityUpdatePackage extends Model
{
    protected $fillable = [
        'security_update_run_id', 'package_name', 'current_version',
        'new_version', 'package_type', 'is_security_update', 'advisory_url', 'selected',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'is_security_update' => 'boolean',
            'selected' => 'boolean',
        ];
    }

    public function run()
    {
        return $this->belongsTo(SecurityUpdateRun::class, 'security_update_run_id');
    }
}
