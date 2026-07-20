<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SecurityUpdateRun extends Model
{
    use HasFactory;

    protected $fillable = [
        'site_id', 'branch_name', 'source_branch', 'update_environment_id', 'status',
        'log', 'started_at', 'finished_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function updateEnvironment()
    {
        return $this->belongsTo(Environment::class, 'update_environment_id');
    }

    public function packages()
    {
        return $this->hasMany(SecurityUpdatePackage::class);
    }

    public function approval()
    {
        return $this->hasOne(SecurityUpdateApproval::class);
    }

    public function isPendingApproval(): bool
    {
        return $this->status === 'awaiting_approval';
    }

    public function isAwaitingSelection(): bool
    {
        return $this->status === 'packages_found';
    }

    public function appendLog(string $line): void
    {
        $this->log = ($this->log ?? '') . '[' . now()->toTimeString() . '] ' . $line . "\n";
        $this->save();
    }
}
