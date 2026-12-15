<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TeamRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

class TeamMembership extends Pivot
{
    protected $table = 'team_user';

    public $incrementing = true;

    #[\Override]
    protected function casts(): array
    {
        return ['role' => TeamRole::class];
    }
}
