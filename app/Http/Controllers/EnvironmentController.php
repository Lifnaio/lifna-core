<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\EnvironmentService;
use App\Services\SiteProvisioningService;
use App\Services\SyncService;
use Illuminate\Http\Request;

class EnvironmentController extends Controller
{
    public function __construct(
        private readonly EnvironmentService $environmentService,
        private readonly SyncService $syncService,
        private readonly SiteProvisioningService $provisioner,
    ) {}

    public function sanitize(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if ($env->isProduction()) {
            return back()->withErrors(['error' => 'Cannot sanitize production. Sanitize only runs on non-prod environments.']);
        }

        $action = app(\App\Services\ActionRecorder::class)
            ->start('sanitize', $site, $env, $request->user(), "Sanitize database on {$env->name}");

        \App\Jobs\SanitizeDatabaseJob::dispatch($env, $action->id)->onQueue('default');

        return back()->with('success', "Sanitize queued for {$env->name}.");
    }

    public function clearCache(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $action = app(\App\Services\ActionRecorder::class)
            ->start('cache_clear', $site, $env, $request->user(), "Clear Drupal cache on {$env->name}");

        $result = $this->provisioner->runDrushCommand($env, 'cache:rebuild');
        $action->update(['log' => ($action->log ?? '') . trim($result['output']) . "\n"]);

        if ($result['success']) {
            $action->succeed("Cache cleared for {$env->name}.");
        } else {
            $action->fail('drush cache:rebuild failed: ' . trim($result['output']));
        }

        return back();
    }

    public function runCron(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $action = app(\App\Services\ActionRecorder::class)
            ->start('cron', $site, $env, $request->user(), "Run Drupal cron on {$env->name}");

        $result = $this->provisioner->runDrushCommand($env, 'cron');
        $action->update(['log' => ($action->log ?? '') . trim($result['output']) . "\n"]);

        if ($result['success']) {
            $action->succeed("Cron ran for {$env->name}.");
        } else {
            $action->fail('drush cron failed: ' . trim($result['output']));
        }

        return back();
    }

    public function drupalLogs(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        // Pull recent watchdog entries; --extended includes the variables/message
        $result = $this->provisioner->runDrushCommand($env, 'watchdog:show --count=50 --extended');

        return view('environments.drupal-logs', compact('site', 'env', 'result'));
    }

    public function revealEnvVar(string $slug, string $envSlug, string $key)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $vars = $env->getEnvVarsDecrypted();
        if (! array_key_exists($key, $vars)) {
            abort(404);
        }

        return response()->json(['key' => $key, 'value' => $vars[$key]]);
    }

    public function envVars(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        return view('environments.env-vars', [
            'site' => $site,
            'env' => $env,
            'envVars' => $env->getEnvVarsDecrypted(),
            'resolvedVars' => $env->resolvedEnvVarsWithSource(),
        ]);
    }

    public function setEnvVar(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'value' => ['required', 'string', 'max:8192'],
        ], [
            'key.regex' => 'Variable name must be UPPER_SNAKE_CASE (e.g. STRIPE_SECRET_KEY).',
        ]);

        $existing = array_key_exists($validated['key'], $env->getEnvVarsDecrypted());
        $verb = $existing ? 'Updated' : 'Added';

        // Manual-deploy envs (production by default) stage env var changes for review
        // before they touch the container. Auto envs apply immediately as before.
        if ($env->envVarsAreStaged()) {
            $pending = $env->getPendingEnvVarsDecrypted() ?? $env->getEnvVarsDecrypted();
            $pending[$validated['key']] = $validated['value'];
            $env->pending_env_vars = $pending;
            $env->save();

            return back()->with('success', "{$verb} {$validated['key']} (staged — click Apply on the env page to restart and activate).");
        }

        $action = app(\App\Services\ActionRecorder::class)
            ->start('env_var_change', $site, $env, $request->user(), "{$verb} env variable {$validated['key']} on {$env->name}");

        $vars = $env->getEnvVarsDecrypted();
        $vars[$validated['key']] = $validated['value'];
        $env->env_vars = $vars;
        $env->save();
        $action->progress(50, 'Recreating container to expose new variable...');

        $ok = $this->provisioner->createEnvironment($site, $env);

        if ($ok) {
            $action->succeed("{$verb} {$validated['key']} and restarted {$env->name}.");

            return back()->with('success', "{$verb} {$validated['key']} and restarted {$env->name}.");
        }

        $action->fail('Container restart failed.');

        return back()->with('error', "Saved {$validated['key']} but container restart failed.");
    }

    public function deleteEnvVar(Request $request, string $slug, string $envSlug, string $key)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if ($env->envVarsAreStaged()) {
            $pending = $env->getPendingEnvVarsDecrypted() ?? $env->getEnvVarsDecrypted();
            unset($pending[$key]);
            $env->pending_env_vars = $pending ?: [];   // empty marker so diff shows "removed"
            $env->save();

            return back()->with('success', "Staged removal of {$key} (click Apply on the env page to restart and activate).");
        }

        $action = app(\App\Services\ActionRecorder::class)
            ->start('env_var_change', $site, $env, $request->user(), "Removed env variable {$key} on {$env->name}");

        $vars = $env->getEnvVarsDecrypted();
        unset($vars[$key]);
        $env->env_vars = $vars ?: null;
        $env->save();
        $action->progress(50, 'Recreating container...');

        $ok = $this->provisioner->createEnvironment($site, $env);

        if ($ok) {
            $action->succeed("Removed {$key} and restarted {$env->name}.");

            return back()->with('success', "Removed {$key} and restarted {$env->name}.");
        }

        $action->fail('Container restart failed.');

        return back()->with('error', "Removed {$key} but container restart failed.");
    }

    /**
     * Promote pending_env_vars → env_vars and restart the container.
     * Only meaningful for manual-deploy envs that have staged changes.
     */
    public function applyPendingEnvVars(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $pending = $env->getPendingEnvVarsDecrypted();
        if ($pending === null) {
            return back()->withErrors(['error' => 'No pending env var changes to apply.']);
        }

        $diff = $env->envVarPendingDiff();
        $action = app(\App\Services\ActionRecorder::class)->start(
            'env_var_change',
            $site,
            $env,
            $request->user(),
            sprintf(
                'Applied %d added, %d changed, %d removed env vars on %s',
                count($diff['added']), count($diff['changed']), count($diff['removed']), $env->name,
            ),
        );

        $env->env_vars = $pending ?: null;
        $env->pending_env_vars = null;
        $env->save();

        $action->progress(50, 'Recreating container with applied variables...');
        $ok = $this->provisioner->createEnvironment($site, $env);
        if ($ok) {
            $action->succeed("Applied env var changes and restarted {$env->name}.");

            return back()->with('success', "Applied env var changes and restarted {$env->name}.");
        }

        $action->fail('Container restart failed after apply.');

        return back()->with('error', "Applied {$env->name} but container restart failed.");
    }

    public function discardPendingEnvVars(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $env->pending_env_vars = null;
        $env->save();

        return back()->with('success', 'Discarded pending env var changes.');
    }

    /**
     * Promote a non-prod environment's branch into production: merges the
     * source branch into prod's branch via the provisioner's git path
     * (which fetches, checks out, merges, and pushes inside the env's
     * container), then queues a manual-trigger deploy of the new prod
     * HEAD. Two Actions land in the activity feed — one for the merge
     * and one for the deploy — so a deploy failure later doesn't visually
     * undo the merge that already succeeded.
     */
    public function promoteToProduction(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if ($env->isProduction()) {
            return back()->withErrors(['error' => 'This is already the production environment.']);
        }

        $prod = $site->productionEnvironment;
        if (! $prod) {
            return back()->withErrors(['error' => 'No production environment to promote to.']);
        }

        if ($env->branch === $prod->branch) {
            return back()->withErrors(['error' => 'Source and target are already on the same branch — nothing to promote.']);
        }

        $action = app(\App\Services\ActionRecorder::class)->start(
            'promote',
            $site,
            $prod,
            $request->user(),
            "Promote {$env->name} ({$env->branch}) → {$prod->name} ({$prod->branch})",
        );
        $action->update(['metadata' => [
            'source_env' => $env->slug,
            'source_branch' => $env->branch,
            'target_branch' => $prod->branch,
        ]]);

        $action->progress(20, "Merging {$env->branch} into {$prod->branch}...");
        $merged = $this->provisioner->mergeBranch($site, $env->branch, $prod->branch);

        if (! $merged) {
            $action->fail(
                "Could not promote {$env->branch} → {$prod->branch}. "
                . 'Either the branches conflict (resolve and push manually, then click Deploy on production), '
                . 'or Lifna does not have write access to your repository (check the Git token has push permission '
                . 'and that no branch protection rule blocks direct pushes to ' . $prod->branch . ').',
            );

            return back()->withErrors(['error' => 'Promote failed — see the activity log for details.']);
        }

        // Open a separate deploy Action up-front so the activity feed shows
        // 'pending → running' instead of nothing during the queue handoff.
        $deployAction = app(\App\Services\ActionRecorder::class)->start(
            'deploy',
            $site,
            $prod,
            $request->user(),
            "Deploy {$prod->branch} (post-promote)",
        );
        $deployAction->update(['status' => 'pending', 'message' => 'Deploy queued (post-promote).']);

        \App\Jobs\DeployEnvironmentJob::dispatch(
            $site,
            $prod,
            $prod->branch,
            $request->user(),
            'manual',
            $deployAction->id,
        )->onQueue('deployments');

        $action->succeed("Merged {$env->branch} → {$prod->branch}; deploy queued.");

        return back()->with('success', "Promoted {$env->name} → {$prod->name}. Deploy is running now.");
    }

    public function show(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $env->load([
            'deployments' => fn ($q) => $q->latest()->take(10),
            'backups' => fn ($q) => $q->latest()->take(5),
        ]);

        return view('environments.show', compact('site', 'env'));
    }

    public function open(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $target = rtrim($env->url, '/');
        if ($this->provisioner->browserInstallPending($env)) {
            $target .= '/core/install.php';
        }

        return redirect()->away($target);
    }

    public function createDevelop(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        if ($site->developEnvironment) {
            return back()->withErrors(['error' => 'Develop environment already exists.']);
        }

        $env = $this->environmentService->createDevelopEnvironment($site);

        return redirect()->route('environments.show', [$site->slug, $env->slug])
            ->with('success', 'Develop environment created.');
    }

    public function createPreview(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'branch' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_\-\/\.]+$/'],
            'source' => ['nullable', 'string', 'in:main,develop'],
        ]);

        try {
            $env = $this->environmentService->createPreviewEnvironment(
                $site,
                $validated['branch'],
                $validated['source'] ?? 'main',
            );
        } catch (\RuntimeException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return redirect()->route('environments.show', [$site->slug, $env->slug])
            ->with('success', "Preview environment created for branch '{$validated['branch']}'.");
    }

    public function sync(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $target = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'source' => ['required', 'string'],
            'mode' => ['nullable', 'in:full,data,code'],
            'confirmed' => ['boolean'],
        ]);

        $source = $site->environments()->where('slug', $validated['source'])->firstOrFail();
        $mode = $validated['mode'] ?? 'full';
        $confirmed = $request->boolean('confirmed');

        $result = $this->syncService->sync($site, $source, $target, $request->user(), $confirmed, $mode);

        if ($result['status'] === 'requires_confirmation') {
            return back()
                ->with('sync_warning', $result['message'])
                ->with('sync_source', $validated['source'])
                ->with('sync_mode', $mode);
        }

        return back()->with('success', $result['message']);
    }

    public function addDomain(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if ($env->isProduction()) {
            return back()->withErrors(['error' => 'Production domain is managed at the site level, not the env level.']);
        }

        $validated = $request->validate([
            'custom_domain' => ['required', 'string', 'max:253', 'regex:/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/i'],
        ]);

        $env->update([
            'custom_domain' => strtolower($validated['custom_domain']),
            'custom_domain_verified' => false,
            'domain_status' => 'pending',
            'ssl_status' => 'none',
            'domain_last_checked_at' => null,
            'domain_check_error' => null,
        ]);

        app(\App\Services\TraefikRouter::class)->regenerate();

        return back()->with('success', "Domain queued for {$env->name}. Add the CNAME at your registrar, then click Verify.");
    }

    public function verifyDomain(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $result = app(\App\Services\DomainVerifier::class)->verifyEnvironment($env);
        if ($env->fresh()->custom_domain_verified) {
            app(\App\Services\TraefikRouter::class)->regenerate();
            \App\Jobs\EnsureTenantCertificatesJob::dispatch($env->id)->onQueue('default');
        }

        return back()->with('success', "Domain check: {$result['message']}");
    }

    public function removeDomain(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $env->update([
            'custom_domain' => null,
            'custom_domain_verified' => false,
            'domain_status' => 'none',
            'ssl_status' => 'none',
            'domain_last_checked_at' => null,
            'domain_check_error' => null,
        ]);
        app(\App\Services\TraefikRouter::class)->regenerate();

        return back()->with('success', "Removed custom domain from {$env->name}.");
    }

    public function destroy(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if ($env->isProduction()) {
            return back()->withErrors(['error' => 'Cannot delete the production environment.']);
        }

        $this->environmentService->deleteEnvironment($env);

        return redirect()->route('sites.show', $site->slug)
            ->with('success', "Environment '{$env->name}' deleted.");
    }

    private function getSiteForUser(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
