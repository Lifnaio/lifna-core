<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClientTask extends Model
{
    /** @use HasFactory<\Database\Factories\ClientTaskFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'agency_id', 'site_id', 'environment_id', 'created_by', 'approved_by',
        'title', 'prompt', 'generated_tasks', 'status', 'client_can_approve',
        'approved_at', 'archived_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'client_can_approve' => 'boolean',
            'approved_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Agency, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isArchived(): bool
    {
        return $this->status === 'archived' || $this->archived_at !== null;
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved' || $this->approved_at !== null;
    }
}
