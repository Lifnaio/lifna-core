<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class McpClient extends Model
{
    protected $fillable = ['client_id', 'name', 'redirect_uris'];

    #[\Override]
    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }

    public function grants(): HasMany
    {
        return $this->hasMany(McpGrant::class);
    }

    public function allowsRedirect(string $uri): bool
    {
        return in_array($uri, $this->redirect_uris ?? [], true);
    }
}
