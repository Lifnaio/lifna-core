<?php

declare(strict_types=1);

namespace App\Services\Repositories;

use App\Models\Site;

class RepositoryProviderFactory
{
    public function __construct(
        private readonly LifnaGitRepositoryProvider $lifna,
        private readonly GitHubRepositoryProvider $github,
    ) {}

    public function for(Site $site): RepositoryProvider
    {
        return $site->git_provider === 'github' || $site->type === 'github' ? $this->github : $this->lifna;
    }
}
