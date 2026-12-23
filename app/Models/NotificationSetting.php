<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IncidentCategory;
use App\Services\Notifications\Incident;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One person's choices, and the last count worked out for them. What is switched off is stored, so a kind of incident or
 * a team added later starts switched on.
 *
 * @property int $id
 * @property int $user_id
 * @property string $stream
 * @property int $badge_count
 * @property int $badge_version
 * @property bool $badge_enabled
 * @property bool $show_names
 * @property list<string>|null $muted_categories
 * @property list<string>|null $muted_groups
 */
class NotificationSetting extends Model
{
    protected $fillable = ['user_id', 'stream', 'badge_count', 'badge_version', 'badge_enabled', 'show_names', 'muted_categories', 'muted_groups'];

    protected $attributes = ['badge_count' => 0, 'badge_version' => 0, 'badge_enabled' => true, 'show_names' => false];

    #[\Override]
    protected function casts(): array
    {
        return [
            'badge_count' => 'integer',
            'badge_version' => 'integer',
            'badge_enabled' => 'boolean',
            'show_names' => 'boolean',
            'muted_categories' => 'array',
            'muted_groups' => 'array',
        ];
    }

    public static function forUser(User $user): self
    {
        return self::query()->firstOrCreate(['user_id' => $user->id], ['stream' => (string) Str::ulid()]);
    }

    public function wantsCategory(IncidentCategory $category): bool
    {
        return ! in_array($category->value, $this->muted_categories ?? [], true);
    }

    public function wantsGroup(string $group): bool
    {
        return ! in_array($group, $this->muted_groups ?? [], true);
    }

    public function wants(Incident $incident): bool
    {
        return $this->wantsCategory($incident->category) && $this->wantsGroup($incident->group);
    }
}
