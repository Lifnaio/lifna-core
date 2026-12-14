<?php

declare(strict_types=1);

namespace App\Services\Repositories;

use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Services\SiteProvisioningService;
use RuntimeException;

class LifnaGitRepositoryProvider implements RepositoryProvider
{
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public function name(): string
    {
        return 'lifna';
    }

    public function branchExists(Site $site, string $branch): bool
    {
        $environment = $site->productionEnvironment;

        return $environment instanceof Environment && in_array($branch, $this->provisioner->listBranches($environment), true);
    }

    public function createBranch(Site $site, string $branch, string $from): void
    {
        if (! $this->branchExists($site, $branch) && ! $this->provisioner->createBranch($site, $branch, $from)) {
            throw new RuntimeException("Could not create security update branch {$branch}.");
        }
    }

    /** @return array{number: string, url: string}|null */
    public function openReview(PilotTask $task): ?array
    {
        return null;
    }

    /** @return list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> */
    public function checks(PilotTask $task): array
    {
        return [];
    }
}
