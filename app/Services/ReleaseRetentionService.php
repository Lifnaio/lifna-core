<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Release;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Expires old release artifacts while keeping every release an environment runs
 * or is about to run, plus the newest few per site for rollback.
 */
class ReleaseRetentionService
{
    public function __construct(private readonly ReleaseArtifactService $artifacts) {}

    /** @return array{expired: int, failed: int} */
    public function prune(bool $dryRun = false): array
    {
        $keep = max(1, config()->integer('lifna.releases.keep_per_site', 5));
        $protected = $this->protectedReleaseIds();
        $result = ['expired' => 0, 'failed' => 0];

        Release::query()
            ->where('status', 'published')
            ->orderBy('site_id')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('site_id')
            ->each(function (Collection $releases) use ($keep, $protected, $dryRun, &$result): void {
                foreach ($releases->slice($keep) as $release) {
                    /** @var Release $release */
                    if (in_array($release->id, $protected, true)) {
                        continue;
                    }
                    if ($dryRun) {
                        $result['expired']++;

                        continue;
                    }

                    try {
                        $this->artifacts->deleteArtifact($release);
                        $release->update(['status' => 'expired', 'expired_at' => now()]);
                        $result['expired']++;
                    } catch (\Throwable $e) {
                        $result['failed']++;
                        Log::warning('Release artifact could not be expired', ['release' => $release->uid, 'error' => $e->getMessage()]);
                    }
                }
            });

        return $result;
    }

    /**
     * Releases live on an environment (its latest successful deployment) or referenced
     * by a deployment that has not finished yet.
     *
     * @return list<int>
     */
    public function protectedReleaseIds(): array
    {
        $inFlight = Deployment::query()
            ->whereNotNull('release_id')
            ->whereIn('status', ['queued', 'pending', 'running'])
            ->pluck('release_id');

        $live = Deployment::query()
            ->whereIn('id', Deployment::query()
                ->selectRaw('MAX(id)')
                ->where('status', 'success')
                ->whereIn('environment_id', Environment::query()->select('id'))
                ->groupBy('environment_id'))
            ->whereNotNull('release_id')
            ->pluck('release_id');

        return array_values($inFlight->merge($live)->map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->unique()->all());
    }
}
