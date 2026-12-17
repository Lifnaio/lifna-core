<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Site;
use App\Models\User;

class SiteBuildStepService
{
    public function __construct(private readonly ActionRecorder $recorder) {}

    /**
     * @param  array<string, string|null>  $scripts  Keyed by environment type; null keeps the saved script.
     * @param  array<string, bool>  $inherit  Keyed by environment type; whether it uses Production's steps instead of its own.
     * @return bool Whether anything changed.
     */
    public function update(Site $site, ?User $user, array $scripts, array $inherit = []): bool
    {
        $next = [];
        $inherits = [];
        $changes = [];
        foreach (Site::BUILD_STEP_TYPES as $type => $label) {
            $before = $site->ownBuildStepsFor($type);
            $after = EnvironmentCommandService::normalise($scripts[$type] ?? $before, '') ?? '';
            if ($after !== '') {
                $next[$type] = $after;
            }
            if ($after !== $before) {
                $changes[$label] = "{$label} build steps" . ($after === '' ? ' (cleared)' : '') . ":\n" . EnvironmentCommandService::diff($before, $after);
            }

            if ($type === 'production') {
                continue;
            }
            $wasInheriting = $site->inheritsProductionBuildSteps($type);
            $isInheriting = $inherit[$type] ?? $wasInheriting;
            if ($isInheriting) {
                $inherits[] = $type;
            }
            if ($isInheriting !== $wasInheriting) {
                $changes[$label] = trim(($changes[$label] ?? '') . "\n" . ($isInheriting
                    ? "{$label} environments now use the Production build steps."
                    : "{$label} environments now use their own build steps."));
            }
        }
        if ($changes === []) {
            return false;
        }

        $labels = implode(', ', array_keys($changes));
        $action = $this->recorder->start('commands_change', $site, null, $user, "Updated site-wide build steps for {$labels}");

        $site->update(['build_steps' => [...$next, 'inherit' => $inherits]]);

        foreach ($changes as $log) {
            $action->appendLog($log);
        }
        $action->update(['metadata' => array_merge($action->metadata ?? [], ['changed' => array_map(strtolower(...), array_keys($changes)), 'scope' => 'site'])]);
        $action->succeed("Updated site-wide build steps for {$labels}. They apply from the next deploy.");

        return true;
    }
}
