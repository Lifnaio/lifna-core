<?php

declare(strict_types=1);

namespace App\Services\Repositories;

use App\Models\PilotTask;
use App\Models\Site;

interface RepositoryProvider
{
    public function name(): string;

    public function branchExists(Site $site, string $branch): bool;

    public function createBranch(Site $site, string $branch, string $from): void;

    /** @return array{number: string, url: string}|null */
    public function openReview(PilotTask $task): ?array;

    /** @return list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> */
    public function checks(PilotTask $task): array;
}
