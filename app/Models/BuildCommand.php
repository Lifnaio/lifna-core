<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function appliesToEnvironment(string $envType): bool
    {
        if (! $this->environments) {
            return true;
        }

        return in_array($envType, $this->environments);
    }
}
