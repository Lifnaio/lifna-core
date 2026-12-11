<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpToolCall extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'mcp_grant_id',
        'user_id',
        'site_id',
        'environment_id',
        'tool',
        'arguments',
        'outcome',
        'message',
    ];

    #[\Override]
    protected function casts(): array
    {
        return ['arguments' => 'array'];
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(McpGrant::class, 'mcp_grant_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
