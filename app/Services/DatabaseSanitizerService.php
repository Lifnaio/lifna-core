<?php

namespace App\Services;

use App\Models\Environment;
use Illuminate\Support\Facades\Log;

class DatabaseSanitizerService
{
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    /**
     * Run the resolved sanitize ruleset against $env's Drupal database.
     * Refuses to run on production environments — sanitize only ever targets non-prod.
     *
     * @return array{success: bool, output: string, applied: int, skipped: int}
     */
    public function sanitize(Environment $env): array
    {
        if ($env->isProduction()) {
            return [
                'success' => false,
                'output' => 'Refusing to sanitize a production environment.',
                'applied' => 0,
                'skipped' => 0,
            ];
        }

        $rules = $this->resolveRules($env);
        $log = '';
        $applied = 0;
        $skipped = 0;

        foreach ($rules as $rule) {
            // Each statement runs on its own so a missing table (e.g. webform module disabled)
            // skips just that rule rather than aborting the whole sanitize.
            $result = $this->provisioner->runSqlOnDrupalDb($env, $rule['sql'] . ';');
            $line = "[{$rule['name']}] " . ($result['success'] ? 'ok' : 'skipped: ' . trim((string) $result['output']));
            $log .= $line . "\n";

            if ($result['success']) {
                $applied++;
            } else {
                $skipped++;
                Log::info('Sanitize rule skipped', ['env' => $env->slug, 'rule' => $rule['name'], 'output' => $result['output']]);
            }
        }

        if (config('lifna.sanitize.rebuild_caches', true)) {
            $cache = $this->provisioner->runDrushCommand($env, 'cache:rebuild');
            $log .= '[cache:rebuild] ' . ($cache['success'] ? 'ok' : 'failed: ' . trim((string) $cache['output'])) . "\n";
        }

        return [
            'success' => true,
            'output' => $log,
            'applied' => $applied,
            'skipped' => $skipped,
        ];
    }

    /**
     * Merge global default rules with per-site overrides:
     * - sanitize_overrides.disable: [rule_name, ...] removes defaults by name
     * - sanitize_overrides.extra:   [{name, sql}, ...] appends custom rules
     *
     * @return list<array{name: string, sql: string}>
     */
    public function resolveRules(Environment $env): array
    {
        $defaults = config('lifna.sanitize.rules', []);
        $overrides = $env->site->sanitize_overrides ?? [];
        $disabled = $overrides['disable'] ?? [];

        $rules = array_values(array_filter(
            $defaults,
            fn (array $rule): bool => ! in_array($rule['name'], $disabled, true),
        ));

        foreach ($overrides['extra'] ?? [] as $extra) {
            if (isset($extra['name'], $extra['sql'])) {
                $rules[] = ['name' => $extra['name'], 'sql' => $extra['sql']];
            }
        }

        return $rules;
    }
}
