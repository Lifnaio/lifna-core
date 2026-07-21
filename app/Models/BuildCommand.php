<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BuildCommand extends Model
{
    protected $fillable = ['site_id', 'name', 'command', 'order', 'enabled', 'environments'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'environments' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function appliesToEnvironment(string $envType): bool
    {
        if (! $this->environments) {
            return true;
        }

        return in_array($envType, $this->environments, true);
    }
}
