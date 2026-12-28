<?php

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\SiteProvisioningService;
use Illuminate\Http\Request;

/**
 * Thin SQL console for the tenant Drupal database. Every query opens an Action so
 * the activity feed records who ran what — same audit pattern as the shell.
 *
 * Execution is delegated to SiteProvisioningService::runSqlOnDrupalDb(), which
 * pipes through `drush sql:cli`, so there is no database-specific controller code.
 */
class DatabaseConsoleController extends Controller
{
    private const int RESULT_CAP_BYTES = 200_000;

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
    ) {}

    public function show(string $slug, string $envSlug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        // The console is a tenant-data tool — even reading data needs write-level
        // permission, since SELECT can leak PII. Agency view-only members can't open it.
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        if (! request()->boolean('modal')) {
            return redirect()->to(route('environments.show', [$site->slug, $env->slug]) . '#database');
        }

        return view('environments.db-console', ['site' => $site, 'env' => $env]);
    }

    public function run(Request $request, string $slug, string $envSlug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'sql' => ['required', 'string', 'max:16384'],
        ]);

        $sql = trim((string) $validated['sql']);

        $action = $this->recorder->start(
            'db_query',
            $site,
            $env,
            $request->user(),
            'SQL query from the database console',
        );
        $action->update(['log' => "-- query --\n{$sql}\n"]);

        $startedAt = microtime(true);
        $result = $this->provisioner->runSqlOnDrupalDb($env, $sql);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $output = (string) ($result['output'] ?? '');
        $truncated = false;
        if (strlen($output) > self::RESULT_CAP_BYTES) {
            $output = substr($output, 0, self::RESULT_CAP_BYTES);
            $truncated = true;
        }

        // The rows are the site's own data, often about people, so Lifna shows them once and keeps no copy.
        $action->update([
            'log' => $action->fresh()?->log . "\n-- " . strlen((string) ($result['output'] ?? '')) . " bytes returned in {$durationMs}ms, not stored --\n"
                . ($result['success'] ? '' : substr(trim($output), 0, 500) . "\n"),
        ]);

        if ($result['success']) {
            $action->succeed("Query ran in {$durationMs}ms.");
        } else {
            $action->fail('Query failed.');
        }

        return response()->json([
            'success' => $result['success'],
            'output' => $output,
            'truncated' => $truncated,
            'duration_ms' => $durationMs,
            'action_id' => $action->id,
        ]);
    }
}
