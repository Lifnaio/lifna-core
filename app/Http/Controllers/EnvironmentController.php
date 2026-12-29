<?php

namespace App\Http\Controllers;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Rules\AvailableCustomDomain;
use App\Rules\TypedName;
use App\Services\Demo\DemoMode;
use App\Services\DrupalWatchdogLogParser;
use App\Services\EnvFileParser;
use App\Services\EnvironmentCacheService;
use App\Services\EnvironmentCommandService;
use App\Services\EnvironmentLogService;
use App\Services\EnvironmentService;
use App\Services\EnvVariableBulkEditor;
use App\Services\EnvVariableOverview;
use App\Services\PerformanceService;
use App\Services\SiteProvisioningService;
use App\Services\SyncService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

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

    public function clearCache(Request $request, string $slug, string $envSlug, EnvironmentCacheService $cache): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $cache->clear($site, $env, $user);

        return back();
    }

    public function runCron(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        $action = app(\App\Services\ActionRecorder::class)
            ->start('cron', $site, $env, $request->user(), "Run Drupal cron on {$env->name}");

        try {
            if ($this->provisioner->browserInstallPending($env)) {
                $message = "Drupal is not installed yet. Complete the browser installer at {$env->url} before running cron.";
                $action->appendLog($message);
                $action->fail($message);

                return back()->withErrors(['error' => $message]);
            }

            $result = $this->provisioner->runDrushCommand($env, 'cron');
        } catch (ServerExecutionUnavailableException $e) {
            $action->fail("Cron could not run: {$e->getMessage()}");

            return back()->withErrors(['error' => "Cron could not run because {$env->label()}'s server is not available. Try again when it is back."]);
        }
        $action->update(['log' => ($action->log ?? '') . trim((string) $result['output']) . "\n"]);

        if ($result['success']) {
            $action->succeed("Cron ran for {$env->name}.");
        } else {
            $action->fail('drush cron failed: ' . trim((string) $result['output']));
        }

        return back();
    }

    public function restartInstaller(Request $request, string $slug, string $envSlug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        $action = app(\App\Services\ActionRecorder::class)
            ->start('installer_reset', $site, $env, $request->user(), "Restart the Drupal installer on {$env->name}");

        $result = $this->provisioner->restartBrowserInstall($env);
        $action->appendLog($result['message']);

        if (! $result['success']) {
            $action->fail($result['message']);

            return back()->withErrors(['error' => $result['message']]);
        }

        $action->succeed($result['message']);

        return back()->with('success', $result['message']);
    }

    public function drupalLogs(Request $request, string $slug, string $envSlug, DrupalWatchdogLogParser $logs, EnvironmentLogService $logService)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        $source = $logService->normaliseSource($request->query('log'));
        $lines = $logService->normaliseLines($request->query('lines'));

        // The environment picker submits ?env=; the environment lives in the path, so move there.
        $picked = $request->string('env')->toString();
        if ($picked !== '' && $picked !== $env->slug && $site->environments()->where('slug', $picked)->exists()) {
            return redirect()->route('environments.drupal-logs', array_filter([$site->slug, $picked, 'log' => $source === 'drupal' ? null : $source]));
        }
        $data = ['site' => $site, 'env' => $env, 'source' => $source, 'lines' => $lines];

        // A read waits for the server to pick up the job, longer while it is busy, so the page opens first and fetches the log itself.
        $bare = $request->boolean('fragment') || $request->boolean('modal');
        if (! $bare && $logService->readsFromServer($source)) {
            return view('environments.drupal-logs', $data + ['pending' => true]);
        }

        if ($source !== 'drupal') {
            return view('environments.drupal-logs', $data + match ($source) {
                'access', 'error' => ['server' => $logService->serverLog($env, $source, $lines)],
                'cron' => ['schedules' => $logService->scheduleRuns($env), 'cronLog' => $logService->cronLog($env)],
                default => ['deployments' => $logService->recentDeployments($env)],
            });
        }

        if ($this->provisioner->browserInstallPending($env)) {
            return view('environments.drupal-logs', $data + [
                'result' => [
                    'success' => false,
                    'output' => "Drupal is not installed yet. Complete the browser installer at {$env->url} before reading watchdog logs.",
                    'exit_code' => null,
                ],
                'entries' => [],
                'groups' => [],
                'installPending' => true,
            ]);
        }

        // Pull recent watchdog entries; --extended includes the variables/message
        $result = $this->provisioner->runDrushCommand($env, 'watchdog:show --count=50 --extended');

        return view('environments.drupal-logs', $data + [
            'result' => $result,
            'entries' => $result['success'] ? $logs->entries($result['output'] ?? '') : [],
            'groups' => $result['success'] ? $logs->grouped($result['output'] ?? '') : [],
            'installPending' => false,
        ]);
    }

    public function revealEnvVar(string $slug, string $envSlug, string $key): JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $vars = $env->getEnvVarsDecrypted();
        if (! array_key_exists($key, $vars)) {
            abort(404);
        }

        return $this->secretResponse(['key' => $key, 'value' => $vars[$key]]);
    }

    /** Variables live in the site's Settings now, with this environment picked. */
    public function envVars(string $slug, string $envSlug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => $env->slug]);
    }

    /** The environment's own settings are a section of its page now. */
    public function settings(string $slug, string $envSlug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        return redirect()->to(route('environments.show', [$site->slug, $env->slug]) . '#settings');
    }

    /** Build and deploy commands live in the site's Settings now, with this environment picked. */
    public function commands(string $slug, string $envSlug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $env->slug]);
    }

    public function updateCommands(Request $request, string $slug, string $envSlug, EnvironmentCommandService $commands): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        $script = EnvironmentCommandService::scriptRules();
        $request->validate([
            'build_commands' => ['present', 'nullable', ...$script],
            'deploy_commands' => ['present', 'nullable', ...$script],
            'inherit_commands' => ['nullable', 'boolean'],
            'inherit_build_commands' => ['nullable', 'boolean'],
            'inherit_deploy_commands' => ['nullable', 'boolean'],
        ]);

        // The old single switch still works for older clients: it sets both.
        $both = $request->has('inherit_commands') ? $request->boolean('inherit_commands') : null;

        // An emptied editor arrives as null; it means "run nothing", not "use the defaults".
        $changed = $commands->update(
            $env,
            $request->user(),
            $request->string('build_commands')->toString(),
            $request->string('deploy_commands')->toString(),
            $request->has('inherit_build_commands') ? $request->boolean('inherit_build_commands') : $both,
            $request->has('inherit_deploy_commands') ? $request->boolean('inherit_deploy_commands') : $both,
        );

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $env->slug])
            ->with('success', $changed ? "Saved. The new commands run on the next deploy to {$env->name}." : 'Nothing changed.');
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
            $env->update(['status' => 'active', 'health_message' => null]);
            if (! $site->environments()->where('status', 'failed')->exists()) {
                $site->update(['status' => 'active']);
            }
            $action->succeed("{$verb} {$validated['key']} and restarted {$env->name}.");

            return back()->with('success', "{$verb} {$validated['key']} and restarted {$env->name}.");
        }

        $env->refresh();
        $action->fail($env->health_message ?: 'Container restart failed.');

        return back()->with('error', "Saved {$validated['key']} but container restart failed.");
    }

    public function exportEnvVars(string $slug, string $envSlug, EnvFileParser $parser): JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        $values = $this->bulkBaseline($env);

        return $this->secretResponse(['text' => $parser->serialize($values), 'values' => (object) $values]);
    }

    public function previewBulkEnvVars(Request $request, string $slug, string $envSlug, EnvVariableBulkEditor $editor): JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'env_text' => ['nullable', 'string', 'max:200000'],
            'replace' => ['nullable', 'boolean'],
        ]);

        $plan = $editor->plan(
            $validated['env_text'] ?? '',
            $this->bulkBaseline($env),
            (bool) ($validated['replace'] ?? false),
            $editor->inheritedSources($site, $env),
        );
        unset($plan['result']);

        return response()->json($plan + ['change_count' => $editor->changeCount($plan)]);
    }

    public function bulkEnvVars(Request $request, string $slug, string $envSlug, EnvVariableBulkEditor $editor): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        // Built by hand rather than $request->validate() so a failure never flashes pasted secrets into the session.
        $validator = validator($request->only('env_text', 'replace', 'env_vars_inheritable', 'share_env_vars_with_previews', 'confirm_removals'), [
            'env_text' => ['nullable', 'string', 'max:200000'],
            'replace' => ['nullable', 'boolean'],
            'env_vars_inheritable' => ['nullable', 'boolean'],
            'share_env_vars_with_previews' => ['nullable', 'boolean'],
            'confirm_removals' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return back()->withErrors($validator, 'bulk');
        }

        $sharingChanged = $request->has('env_vars_inheritable') && $request->boolean('env_vars_inheritable') !== $env->env_vars_inheritable;
        $previewSharingChanged = $request->has('share_env_vars_with_previews') && $request->boolean('share_env_vars_with_previews') !== $env->share_env_vars_with_previews;
        $text = $request->string('env_text')->toString();
        if (trim($text) === '' && ! $request->boolean('replace') && ! $sharingChanged && ! $previewSharingChanged) {
            return back()->withErrors(['env_text' => 'Add at least one KEY=value line.'], 'bulk');
        }

        $plan = $editor->plan($text, $this->bulkBaseline($env), $request->boolean('replace'), $editor->inheritedSources($site, $env));

        if ($plan['errors'] !== []) {
            return back()->withErrors(array_map(fn (array $e): string => "Line {$e['line']}: {$e['message']}", $plan['errors']), 'bulk');
        }
        if ($plan['removed'] !== [] && ! $request->boolean('confirm_removals')) {
            return back()->withErrors(['confirm_removals' => 'Confirm removing ' . implode(', ', array_column($plan['removed'], 'key')) . ' before saving.'], 'bulk');
        }

        $sharingNote = '';
        if ($previewSharingChanged) {
            $env->update(['share_env_vars_with_previews' => $request->boolean('share_env_vars_with_previews')]);
            $sharingNote .= $env->share_env_vars_with_previews
                ? " Previews now get {$env->name}'s variables from their next restart."
                : " Previews stop getting {$env->name}'s variables from their next restart.";
        }
        if ($sharingChanged) {
            // Only inheriting environments see this, and like project variables they pick it up on their next restart.
            $env->update(['env_vars_inheritable' => $request->boolean('env_vars_inheritable')]);
            $sharingNote .= $env->env_vars_inheritable
                ? " Other environments now inherit {$env->name}'s variables from their next restart."
                : " Other environments stop inheriting {$env->name}'s variables from their next restart.";
        }

        if ($editor->changeCount($plan) === 0) {
            return back()->with('success', $sharingNote !== '' ? ltrim($sharingNote) : "Nothing to change on {$env->name}. Every value matches what is already set.");
        }

        $summary = $editor->summary($plan);

        if ($env->envVarsAreStaged()) {
            $env->setPendingEnvVarsAttribute($plan['result']);
            $env->save();

            return back()->with('success', "Staged {$summary} on {$env->name}. Click Apply to restart and activate.{$sharingNote}");
        }

        $action = app(\App\Services\ActionRecorder::class)
            ->start('env_var_change', $site, $env, $request->user(), "Bulk edited env variables on {$env->name} ({$summary})");

        $env->setEnvVarsAttribute($plan['result'] ?: null);
        $env->save();
        $action->progress(50, 'Recreating container to expose new variables...');

        if ($this->provisioner->createEnvironment($site, $env)) {
            $env->update(['status' => 'active', 'health_message' => null]);
            if (! $site->environments()->where('status', 'failed')->exists()) {
                $site->update(['status' => 'active']);
            }
            $action->succeed("Saved {$summary} and restarted {$env->name}.");

            return back()->with('success', "Saved {$summary} and restarted {$env->name}.{$sharingNote}");
        }

        $env->refresh();
        $action->fail($env->health_message ?: 'Container restart failed.');

        return back()->with('error', "Saved {$summary} but the container restart failed.");
    }

    /**
     * What a bulk edit is compared against: staged values when there are any, so edits stack.
     *
     * @return array<string, string>
     */
    private function bulkBaseline(Environment $env): array
    {
        return $env->envVarsAreStaged()
            ? ($env->getPendingEnvVarsDecrypted() ?? $env->getEnvVarsDecrypted())
            : $env->getEnvVarsDecrypted();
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
            $env->update(['status' => 'active', 'health_message' => null]);
            if (! $site->environments()->where('status', 'failed')->exists()) {
                $site->update(['status' => 'active']);
            }
            $action->succeed("Removed {$key} and restarted {$env->name}.");

            return back()->with('success', "Removed {$key} and restarted {$env->name}.");
        }

        $env->refresh();
        $action->fail($env->health_message ?: 'Container restart failed.');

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
            $env->update(['status' => 'active', 'health_message' => null]);
            if (! $site->environments()->where('status', 'failed')->exists()) {
                $site->update(['status' => 'active']);
            }
            $action->succeed("Applied env var changes and restarted {$env->name}.");

            return back()->with('success', "Applied env var changes and restarted {$env->name}.");
        }

        $env->refresh();
        $action->fail($env->health_message ?: 'Container restart failed after apply.');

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

    public function show(string $slug, string $envSlug): View
    {
        $site = $this->getSiteForUser($slug);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        $env->load([
            'deployments' => fn ($q) => $q->latest()->take(10),
            'backups' => fn ($q) => $q->latest()->take(5),
        ]);

        $performance = app(PerformanceService::class);

        return view('environments.show', [
            'site' => $site,
            'env' => $env,
            'environments' => app(EnvVariableOverview::class)->environments($site)->reject(fn (Environment $other): bool => $other->type === 'update')->values(),
            'performance' => $performance->enabled() && $env instanceof Environment ? $performance->summary($env) : null,
            'canEdit' => request()->user()?->can('update', $site) ?? false,
            'parentOptions' => $env->isProduction() ? collect() : Environment::query()
                ->whereBelongsTo($site)
                ->whereKeyNot($env->id)
                ->orderBy('name')
                ->get()
                ->reject(fn (Environment $candidate): bool => $this->wouldCreateParentCycle($env, $candidate))
                ->values(),
            'phpVersions' => $env->phpVersionChoices(),
        ]);
    }

    public function open(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if (DemoMode::enabled() && $env instanceof Environment) {
            // Nothing runs behind the example data, so opening the installer finishes it and the journey can go on.
            if ($this->provisioner->browserInstallPending($env) && $request->user()?->can('update', $site)) {
                $env->update(['drupal_installed_at' => now()]);

                return redirect()->route('sites.show', $site->slug)
                    ->with('success', 'On a real site the Drupal installer opens here. This demo has finished it for you.');
            }

            return redirect()->route('environments.show', [$site->slug, $env->slug])
                ->with('info', 'This is example data, so there is no website to visit. On a real site this opens ' . $env->label() . '.');
        }

        $hasVerifiedProductionDomain = $env->isProduction()
            && ($site->custom_domain_verified || $site->domains()->where('verified', true)->exists());
        $target = rtrim($hasVerifiedProductionDomain ? $site->main_url : $env->url, '/');
        if ($this->provisioner->browserInstallPending($env)) {
            $target .= '/core/install.php';
        }

        return redirect()->away($target);
    }

    public function adminLogin(Request $request, string $slug, string $envSlug): RedirectResponse|JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }

        if (blank($env->server_path)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => "{$env->name} is not provisioned yet."], 422);
            }

            return back()->withErrors(['error' => "{$env->name} is not provisioned yet."]);
        }

        $key = 'drupal-admin-login:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $message = 'Too many admin login links requested recently. Try again in '
                . RateLimiter::availableIn($key) . 's.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 429);
            }

            return back()->withErrors([
                'error' => $message,
            ]);
        }
        RateLimiter::hit($key, 60);

        $action = app(\App\Services\ActionRecorder::class)
            ->start('drupal_admin_login', $site, $env, $user, "Admin login link requested for {$env->name}");

        try {
            $result = $this->provisioner->runDrushCommand($env, 'user:login --uid=1');
        } catch (\Throwable $e) {
            report($e);
            $result = ['success' => false, 'output' => $e->getMessage()];
        }
        if (! $result['success']) {
            $action->fail('drush user:login failed: ' . trim((string) $result['output']));

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Could not create a Drupal admin login link. Check the environment health and try again.'], 422);
            }

            return back()->withErrors(['error' => 'Could not create a Drupal admin login link. Check the environment health and try again.']);
        }

        $loginUrl = $this->firstUrlFromOutput((string) $result['output']);
        if ($loginUrl === null) {
            $action->fail('drush user:login did not return a login URL.');

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Drush did not return a Drupal admin login link.'], 422);
            }

            return back()->withErrors(['error' => 'Drush did not return a Drupal admin login link.']);
        }

        $action->succeed("Admin login link opened for {$env->name}.");

        if ($request->expectsJson()) {
            return response()->json(['url' => $loginUrl]);
        }

        return redirect()->away($loginUrl);
    }

    public function createDevelop(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        if ($site->developEnvironment) {
            return back()->withErrors(['error' => 'Develop environment already exists.']);
        }

        if (! $site->canAddTestEnvironment()) {
            return back()->withErrors(['error' => 'Maximum test environments reached (' . config('lifna.max_preview_environments') . ').']);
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
            'source' => ['nullable', 'string', 'max:63'],
        ], ['branch.required' => 'Choose a branch from the list.']);

        if ($site->environments()->where('branch', $validated['branch'])->exists()) {
            return back()->withErrors(['branch' => 'That branch already has an active environment.']);
        }

        if (! $site->canAddTestEnvironment()) {
            return back()->withErrors(['error' => 'Maximum test environments reached (' . config('lifna.max_preview_environments') . ').']);
        }

        $sourceSlug = $validated['source'] ?? $site->productionEnvironment?->slug ?? 'main';
        $sourceEnv = $site->environments()->where('slug', $sourceSlug)->first();
        if (! $sourceEnv) {
            return back()->withErrors(['source' => 'Choose an existing parent environment.']);
        }

        if ($this->environmentService->branchIsMissing($site, $validated['branch'])) {
            return back()->withInput()->withErrors(['branch' => "GitHub has no branch called '{$validated['branch']}'. Push it to GitHub first, then choose it from the list."]);
        }

        try {
            $env = $this->environmentService->createPreviewEnvironment(
                $site,
                $validated['branch'],
                $sourceEnv->slug,
            );
        } catch (\RuntimeException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return redirect()->route('environments.show', [$site->slug, $env->slug])
            ->with('success', "Preview environment created for branch '{$validated['branch']}'.");
    }

    public function setParent(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        if ($env->isProduction()) {
            return back()->withErrors(['source' => 'Production is the root environment.']);
        }

        $validated = $request->validate([
            'source' => ['required', 'string', 'max:63'],
        ]);

        $source = $site->environments()
            ->where('slug', $validated['source'])
            ->where('id', '!=', $env->id)
            ->first();

        if (! $source) {
            return back()->withErrors(['source' => 'Choose an existing parent environment.']);
        }

        if ($this->wouldCreateParentCycle($env, $source)) {
            return back()->withErrors(['source' => 'Choose a parent above this environment, not one of its children.']);
        }

        $env->update(['source_environment_id' => $source->id]);

        return back()->with('success', "{$env->name} now branches from {$source->name}.");
    }

    public function setPhpVersion(Request $request, string $slug, string $envSlug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'php_version' => ['required', Rule::in($env->phpVersionChoices())],
            'confirm_runtime_change' => ['accepted'],
        ]);

        $this->environmentService->changePhpVersion($env, $validated['php_version'], $request->user());

        return back()->with('success', "{$env->name} now runs PHP {$validated['php_version']}.");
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
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        if ($env->isProduction()) {
            return back()->withErrors(['error' => 'Production domain is managed at the site level, not the env level.']);
        }

        $validated = $request->validate([
            'custom_domain' => ['required', 'string', 'max:253', 'regex:/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/i', new AvailableCustomDomain(environment: $env)],
        ]);

        $env->update([
            'custom_domain' => strtolower((string) $validated['custom_domain']),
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
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        $result = app(\App\Services\DomainVerifier::class)->verifyEnvironment($env);
        if ($env->fresh()?->custom_domain_verified) {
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

    public function destroy(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        if ($env->isProduction()) {
            return back()->withErrors(['error' => 'Cannot delete the production environment.']);
        }

        $request->validate(['confirm_name' => [new TypedName($env->label())]]);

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

    private function firstUrlFromOutput(string $output): ?string
    {
        if (! preg_match('/https?:\/\/[^\s<>"\']+/i', $output, $matches)) {
            return null;
        }

        return rtrim($matches[0], '.,;)');
    }

    private function wouldCreateParentCycle(Environment $env, Environment $source): bool
    {
        $visited = [$env->id => true];
        $current = $source;

        while ($current) {
            if (isset($visited[$current->id])) {
                return true;
            }

            $visited[$current->id] = true;
            $current = $current->source;
        }

        return false;
    }
}
