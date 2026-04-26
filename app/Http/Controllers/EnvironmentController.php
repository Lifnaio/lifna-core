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

    public function clearCache(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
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
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        // Pull recent watchdog entries; --extended includes the variables/message
        $result = $this->provisioner->runDrushCommand($env, 'watchdog:show --count=50 --extended');

        return view('environments.drupal-logs', compact('site', 'env', 'result'));
    }

    public function revealEnvVar(string $slug, string $envSlug, string $key)
    {
        $site = $this->getSiteForUser($slug);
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
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        return view('environments.env-vars', [
            'site' => $site,
            'env' => $env,
            'envVars' => $env->getEnvVarsDecrypted(),
        ]);
    }

    public function setEnvVar(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'value' => ['required', 'string', 'max:8192'],
        ], [
            'key.regex' => 'Variable name must be UPPER_SNAKE_CASE (e.g. STRIPE_SECRET_KEY).',
        ]);

        $existing = array_key_exists($validated['key'], $env->getEnvVarsDecrypted());
        $verb = $existing ? 'Updated' : 'Added';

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
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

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

    public function createDevelop(string $slug)
    {
        $site = $this->getSiteForUser($slug);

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
