<?php

namespace App\Enums;

enum TeamRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Viewer = 'viewer';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Everything, including owners and deleting the team',
            self::Admin => 'Members, invitations and every team site, including deleting sites',
            self::Developer => 'Create sites, deploy, and change settings and variables',
            self::Viewer => 'Read only',
        };
    }

    public function canManageMembers(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    public function canDeleteSites(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    public function canChangeSites(): bool
    {
        return $this !== self::Viewer;
    }
}
