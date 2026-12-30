<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Site;
use App\Services\PodJobService;
use App\Services\QueueBacklog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\Process\Process;

class ActionController extends Controller
{
    public function index(string $slug): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        $filter = request('activity_filter', 'all');
        $actions = $site->actions()
            ->with(['environment', 'user', 'site'])
            ->when($filter === 'failed', fn ($query) => $query->where('status', 'failed'))
            ->when(in_array($filter, ['deploy', 'sync', 'cron'], true), fn ($query) => $query->where('type', $filter))
            ->paginate(20)
            ->withQueryString();

        return view('actions.index', [
            'site' => $site,
            'actions' => $actions,
            'filter' => $filter,
        ]);
    }

    public function show(string $slug, Action $action): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);
        abort_unless($action->site_id === $site->id, 404);

        $this->hideConsoleLog($site, $action);
        if ($action->environment instanceof Environment) {
            app(\App\Services\SelectedEnvironment::class)->use($action->environment);
        }

        return view('actions.show', [
            'site' => $site,
            'action' => $action->load('environment', 'user'),
        ]);
    }

    public function showJson(string $slug, Action $action)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);
        abort_unless($action->site_id === $site->id, 404);

        $action->load('environment', 'user');
        $this->hideConsoleLog($site, $action);

        return response()->json([
            'id' => $action->id,
            'type' => $action->type,
            'type_label' => $action->type_label,
            'status' => $action->status,
            'operation_state' => $action->operation_state,
            'progress' => $action->progress,
            'message' => $action->message,
            'step_line' => $action->currentStepLine(),
            'queue_note' => app(QueueBacklog::class)->note($action),
            'log' => $action->log,
            'metadata' => $action->metadata,
            'steps' => $action->steps ?? [],
            'steps_html' => $action->steps ? view('components.partials.action-steps', ['action' => $action])->render() : null,
            'environment_name' => $action->environment?->name,
            'user_name' => $action->user?->name,
            'started_at_human' => $action->started_at?->diffForHumans(),
            'duration_seconds' => $action->duration_seconds,
            'is_running' => $action->isRunning(),
            'can_retry' => $action->status === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision']),
            'can_cancel' => $action->isRunning(),
            'cancel_url' => route('actions.cancel', [$site->slug, $action->id]),
            'retry_url' => route('actions.retry', [$site->slug, $action->id]),
            'csrf' => csrf_token(),
            'panel_html' => $action->isRunning()
                ? null
                : view('components.live-action-strip', [
                    'action' => $action,
                    'site' => $site,
                ])->render(),
        ]);
    }

    // The consoles need the right to change the site, so what was typed and printed in them does too.
    private function hideConsoleLog(Site $site, Action $action): void
    {
        if (in_array($action->type, Action::CONSOLE_TYPES, true) && Gate::denies('update', $site)) {
            $action->setAttribute('log', null);
            $action->setAttribute('message', $action->type_label);
        }
    }

    public function retry(\Illuminate\Http\Request $request, string $slug, Action $action)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize($action->type === 'deploy' ? 'deploy' : 'update', $site);
        abort_unless($action->site_id === $site->id, 404);

        if ($action->status !== 'failed') {
            return back()->with('error', 'Only failed actions can be retried.');
        }

        $env = $action->environment;
        $meta = $action->metadata ?? [];
        $user = $request->user();
        if (! $env instanceof Environment && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron'], true)) {
            return back()->with('error', 'This action is not attached to an environment.');
        }
        $environmentName = $env instanceof Environment ? $env->name : 'environment';

        return match ($action->type) {
            'deploy' => $this->retryDeploy($site, $env, $user, $meta['branch'] ?? $env?->branch),
            'sync' => $this->retrySync($env, $user, $meta['source_id'] ?? null, $meta['mode'] ?? 'full'),
            'cache_clear' => $this->retryDrushCommand($site, $env, $user, 'cache_clear', 'cache:rebuild', "Clear Drupal cache on {$environmentName}"),
            'cron' => $this->retryDrushCommand($site, $env, $user, 'cron', 'cron', "Run Drupal cron on {$environmentName}"),
            // Retrying the whole site would recreate its live environment, so an added one is retried on its own.
            'provision' => $env instanceof Environment && ! $env->isProduction()
                ? $this->retryEnvironment($env, $user)
                : $this->retryProvision($site, $user),
            default => back()->with('error', "Retry not supported for action type '{$action->type}'."),
        };
    }

    private function retryEnvironment(Environment $env, ?\App\Models\User $user): RedirectResponse
    {
        try {
            app(\App\Services\EnvironmentService::class)->retryCreation($env, $user);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Setting up {$env->name} again.");
    }

    private function retryProvision(Site $site, ?\App\Models\User $user)
    {
        $this->authorize('update', $site);

        if ($site->actions()->whereIn('status', ['pending', 'running'])->exists()) {
            return back()->with('error', 'A provisioning or deployment action is already in progress.');
        }

        $site->update(['status' => 'provisioning']);
        $site->environments()
            ->where('type', 'production')
            ->where('status', 'failed')
            ->whereNull('server_path')
            ->update(['status' => 'provisioning', 'health_message' => 'Provisioning re-queued.']);

        $recorder = app(\App\Services\ActionRecorder::class);
        $action = $recorder->start('provision', $site, null, $user, "Retry: Provisioning site {$site->name}");
        $action->update(['status' => 'pending', 'message' => 'Provisioning queued (retry).']);

        \App\Jobs\ProvisionSiteJob::dispatch($site, $action->id)->onQueue('provisioning');

        return back()->with('success', 'Provisioning re-queued.');
    }

    private function retryDeploy(Site $site, ?Environment $env, ?\App\Models\User $user, ?string $branch)
    {
        if (! $env || ! $branch) {
            return back()->with('error', 'Cannot retry deploy: missing environment or branch.');
        }
        if (blank($env->server_path)) {
            return $this->retryProvision($site, $user);
        }
        if ($env->status === 'deploying') {
            return back()->with('error', 'A deployment is already in progress.');
        }

        $recorder = app(\App\Services\ActionRecorder::class);
        $action = $recorder->start('deploy', $site, $env, $user, "Retry: Deploy {$branch} to {$env->name}");
        $action->update(['status' => 'pending', 'message' => 'Deployment queued (retry).', 'metadata' => ['branch' => $branch]]);

        \App\Jobs\DeployEnvironmentJob::dispatch($site, $env, $branch, $user, 'manual', $action->id)
            ->onQueue('deployments');

        return back()->with('success', 'Deploy re-queued.');
    }

    private function retrySync(?Environment $env, $user, ?int $sourceId, string $mode)
    {
        if (! $env || ! $sourceId) {
            return back()->with('error', 'Cannot retry sync: missing environment or source.');
        }
        $source = Environment::query()->where('site_id', $env->site_id)->find($sourceId);
        if (! $source) {
            return back()->with('error', 'Original sync source no longer exists.');
        }

        $env->update(['status' => 'syncing', 'health_message' => "Sync re-queued ({$mode}: {$source->name} → {$env->name})"]);
        \App\Jobs\SyncEnvironmentJob::dispatch($source, $env, $user->id, $mode)->onQueue('default');

        return back()->with('success', 'Sync re-queued.');
    }

    private function retryDrushCommand(Site $site, ?Environment $env, ?\App\Models\User $user, string $type, string $drush, string $message)
    {
        if (! $env instanceof Environment) {
            return back()->with('error', 'Cannot retry: missing environment.');
        }
        $recorder = app(\App\Services\ActionRecorder::class);
        $provisioner = app(\App\Services\SiteProvisioningService::class);

        $action = $recorder->start($type, $site, $env, $user, "Retry: {$message}");
        $result = $provisioner->runDrushCommand($env, $drush);
        $action->update(['log' => ($action->log ?? '') . trim((string) $result['output']) . "\n"]);

        if ($result['success']) {
            $action->succeed('Done.');
        } else {
            $action->fail("drush {$drush} failed: " . trim((string) $result['output']));
        }

        return back();
    }

    public function cancel(string $slug, Action $action, PodJobService $podJobs)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        abort_unless($action->site_id === $site->id, 404);

        $wasPending = false;
        $refusal = DB::transaction(function () use (&$action, &$wasPending): ?string {
            $action = Action::query()->lockForUpdate()->findOrFail($action->id);
            if (! $action->isRunning()) {
                return 'This action is no longer running.';
            }
            if ($action->type === 'deploy' && ($action->metadata['changing_site'] ?? false) === true) {
                return 'This deploy is already changing the site, so it can no longer be cancelled safely.';
            }
            $wasPending = $action->status === 'pending';
            $action->update([
                'status' => 'cancelled',
                'message' => 'Cancelled by user.',
                'finished_at' => now(),
            ]);

            return null;
        });
        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }
        $action->appendLog('Cancelled by user.');

        // If the env got stuck in a working state, restore it
        if ($action->environment && in_array($action->environment->status, ['syncing', 'deploying', 'provisioning'], true)) {
            $neverCreated = $action->type === 'provision' && blank($action->environment->server_path);
            $action->environment->update(['status' => $neverCreated ? 'failed' : 'active', 'health_message' => 'Action cancelled.']);
        }

        if ($wasPending) {
            // Pending = job is queued but worker hasn't picked it up. Wipe it from the jobs table.
            DB::table('jobs')->where('payload', 'like', '%"actionId";i:' . $action->id . '%')->delete();

            return back()->with('success', "Cancelled queued action #{$action->id}.");
        }

        if ($action->type === 'deploy') {
            // The deploy stops itself at its next check; ending its fetch saves it waiting that out.
            PodJob::where('environment_id', $action->environment_id)
                ->where('operation', 'git.fetch')
                ->whereNotIn('status', PodJob::FINAL)
                ->where('created_at', '>=', $action->started_at)
                ->get()
                ->each(fn (PodJob $job) => $podJobs->cancel($job));

            return back()->with('success', 'Deploy cancelled. Nothing on the site was changed.');
        }

        if ($action->type === 'provision' && $action->environment_id !== null) {
            $steps = PodJob::where('environment_id', $action->environment_id)
                ->whereNotIn('status', PodJob::FINAL)
                ->where('created_at', '>=', $action->started_at)
                ->get();
            if ($steps->isNotEmpty()) {
                $steps->each(fn (PodJob $job) => $podJobs->cancel($job));

                return back()->with('success', 'Setup cancelled. The server stops working on it the next time it reports in.');
            }
        }

        // Running = worker is mid-job. Restart the local daemon to kill it.
        $process = new Process(['supervisorctl', 'restart', 'webextradaemons:queue']);
        $process->setTimeout(15);
        $process->run();

        return back()->with('success', "Cancelled running action #{$action->id} (queue worker restarted).");
    }
}
