<?php

namespace App\Services\Repositories;

use App\Models\PilotTask;
use App\Models\Site;
use App\Services\GitHubService;
use App\Services\SiteProvisioningService;

class GitHubRepositoryProvider implements RepositoryProvider
{
    public function __construct(
        private readonly GitHubService $github,
        private readonly SiteProvisioningService $provisioner,
    ) {}

    public function name(): string
    {
        return 'github';
    }

    public function branchExists(Site $site, string $branch): bool
    {
        return in_array($branch, $this->github->branches($site), true);
    }

    public function createBranch(Site $site, string $branch, string $from): void
    {
        if (! $this->branchExists($site, $branch)) {
            $this->github->createBranch($site, $branch, $from);
        }

        $this->provisioner->createBranch($site, $branch, $from);
    }

    /** @return array{number: string, url: string}|null */
    public function openReview(PilotTask $task): ?array
    {
        return $this->github->createSecurityPullRequest($task);
    }

    /** @return list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> */
    public function checks(PilotTask $task): array
    {
        $site = $task->site;
        if (! $site instanceof Site) {
            return [];
        }

        return $this->github->checksForRef($site, $task->commit_sha ?: $task->branch);
    }
}
