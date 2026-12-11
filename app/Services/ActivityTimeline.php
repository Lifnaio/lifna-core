<?php

namespace App\Services;

use App\Models\Action;
use Illuminate\Support\Collection;

class ActivityTimeline
{
    private const array COLLAPSIBLE_TYPES = ['cron'];

    /**
     * Folds back-to-back successful runs of noisy scheduled types into one entry
     * so a quiet hour of cron doesn't push deploys out of the list.
     *
     * @param  iterable<Action>  $actions  newest first
     * @return Collection<int, array{action: Action, runs: Collection<int, Action>}>
     */
    public function collapse(iterable $actions, int $limit): Collection
    {
        $entries = collect();

        foreach ($actions as $action) {
            $last = $entries->last();
            if ($last && $this->canMerge($last['action'], $action)) {
                $last['runs']->push($action);

                continue;
            }
            if ($entries->count() === $limit) {
                break;
            }
            $entries->push(['action' => $action, 'runs' => collect([$action])]);
        }

        return $entries;
    }

    private function canMerge(Action $head, Action $next): bool
    {
        return in_array($head->type, self::COLLAPSIBLE_TYPES, true)
            && $head->type === $next->type
            && $head->status === 'success'
            && $next->status === 'success';
    }
}
