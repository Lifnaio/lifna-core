<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ReleaseArtifactException;
use App\Models\Site;
use App\Services\ReleaseBuilder;
use Illuminate\Console\Command;

class BuildReleaseCommand extends Command
{
    protected $signature = 'lifna:build-release {site : Site slug} {commit : Full 40-character commit SHA} {--ref= : Branch or tag the commit came from} {--environment-type=production : Which build commands apply}';

    protected $description = 'Build and publish a signed release from one commit in an isolated container';

    public function handle(ReleaseBuilder $builder): int
    {
        if (! config()->boolean('lifna.releases.enabled')) {
            $this->error('Artifact deploys are off. Set LIFNA_ARTIFACT_DEPLOYS=true on a test installation first.');

            return self::FAILURE;
        }

        $site = Site::query()->where('slug', (string) $this->argument('site'))->first();
        if (! $site instanceof Site) {
            $this->error('No site with that slug.');

            return self::FAILURE;
        }

        $ref = $this->option('ref');

        try {
            $release = $builder->build($site, (string) $this->argument('commit'), is_string($ref) ? $ref : null, (string) $this->option('environment-type'));
        } catch (ReleaseArtifactException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Published release {$release->uid} ({$release->artifact_digest}, {$release->artifact_size} bytes).");

        return self::SUCCESS;
    }
}
