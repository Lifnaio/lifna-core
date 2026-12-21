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
        $preview = strlen($sql) > 80 ? substr($sql, 0, 80) . '…' : $sql;

        $action = $this->recorder->start(
            'db_query',
            $site,
            $env,
            $request->user(),
            "SQL: {$preview}",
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

        $action->update([
            'log' => $action->fresh()->log . "\n-- output (" . ($truncated ? 'truncated' : 'full') . ", {$durationMs}ms) --\n{$output}\n",
        ]);

        if ($result['success']) {
            $action->succeed("Query ran in {$durationMs}ms.");
        } else {
            $action->fail('Query failed: ' . substr(trim($output), 0, 500));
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
