<?php

declare(strict_types=1);

namespace App\Enums;

/** How a live site's own share of its server's spare memory is split between its web server, database and cache. */
enum ResourcePreset: string
{
    case Balanced = 'balanced';
    case Database = 'database';
    case Web = 'web';

    public function label(): string
    {
        return match ($this) {
            self::Balanced => 'Balanced',
            self::Database => 'Database-heavy',
            self::Web => 'Traffic-heavy',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Balanced => 'Right for most sites.',
            self::Database => 'Big catalogues, lots of content, complex listings and searches.',
            self::Web => 'Many visitors at once, or pages that take PHP a lot of work.',
        };
    }

    /** Percent of the site's spare memory. The web server gets what is left. */
    public function databaseShare(): int
    {
        return match ($this) {
            self::Balanced => 40,
            self::Database => 65,
            self::Web => 20,
        };
    }

    public function cacheShare(): int
    {
        return 10;
    }

    /** Docker's CPU weight for the database when the server is busy. Every other container has 1024. */
    public function databaseCpuShares(): int
    {
        return match ($this) {
            self::Balanced => 2048,
            self::Database => 4096,
            self::Web => 1024,
        };
    }
}
