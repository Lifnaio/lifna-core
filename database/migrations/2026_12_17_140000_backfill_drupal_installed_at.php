<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // A successful deploy that didn't skip drush (no drupal_post_install step) proves Drupal bootstrapped.
    public function up(): void
    {
        DB::table('deployments')
            ->where('status', 'success')
            ->whereNotNull('environment_id')
            ->select(['environment_id', 'steps', 'finished_at', 'created_at'])
            ->orderBy('id')
            ->chunk(500, function ($deployments): void {
                foreach ($deployments as $deployment) {
                    $steps = json_decode((string) $deployment->steps, true);
                    if (! is_array($steps)) {
                        continue;
                    }
                    if (collect($steps)->contains(fn ($step): bool => is_array($step) && ($step['step'] ?? null) === 'drupal_post_install')) {
                        continue;
                    }

                    DB::table('environments')
                        ->where('id', $deployment->environment_id)
                        ->whereNull('drupal_installed_at')
                        ->update(['drupal_installed_at' => $deployment->finished_at ?? $deployment->created_at]);
                }
            });
    }

    // Backfilled and genuinely detected marks can't be told apart, so rolling back keeps both.
    public function down(): void {}
};
