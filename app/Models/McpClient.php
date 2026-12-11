<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $client_id
 * @property string $name
 * @property list<string> $redirect_uris
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class McpClient extends Model
{
    protected $fillable = ['client_id', 'name', 'redirect_uris'];

    #[\Override]
    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }

    /** @return HasMany<McpGrant, $this> */
    public function grants(): HasMany
    {
        return $this->hasMany(McpGrant::class);
    }

    public function allowsRedirect(string $uri): bool
    {
        return in_array($uri, $this->redirect_uris, true);
    }
}
