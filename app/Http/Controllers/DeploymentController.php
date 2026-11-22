<?php

namespace App\Http\Controllers;

use App\Jobs\DeployEnvironmentJob;
use App\Jobs\ReleaseDeploymentQueueJob;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Services\ActionRecorder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeploymentController extends Controller
{
    public function index(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $deployments = $site->deployments()->with(['environment', 'triggeredBy'])->paginate(20);

        return view('deployments.index', ['site' => $site, 'deployments' => $deployments]);
    }

    public function show(string $slug, Deployment $deployment)
    {
        $site = $this->getSiteForUser($slug);
        $deployment->load(['environment', 'triggeredBy']);

        return view('deployments.show', ['site' => $site, 'deployment' => $deployment]);
    }

    public function deploy(Request $request, string $slug, string $envSlug, ActionRecorder $recorder)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        /** @var Environment $env */
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $action = DB::transaction(function () use ($site, $env, $request, $recorder): ?\App\Models\Action {
            /** @var Environment $lockedEnv */
            $lockedEnv = Environment::query()->lockForUpdate()->findOrFail($env->id);
            $hasActiveDeployment = $lockedEnv->actions()
                ->where('type', 'deploy')
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasActiveDeployment) {
                return null;
            }

            $action = $recorder->start('deploy', $site, $lockedEnv, $request->user(), "Deploy {$lockedEnv->branch} to {$lockedEnv->name} (queued)");
            $action->update([
                'status' => 'pending',
                'message' => 'Deployment accepted and queued.',
                'metadata' => [
                    'branch' => $lockedEnv->branch,
                    'trigger' => 'manual',
                ],
            ]);
            $action->setSteps([
                ['key' => 'backup', 'label' => 'Creating pre-deployment backup'],
                ['key' => 'prepare_release', 'label' => 'Preparing the release'],
                ['key' => 'composer', 'label' => 'Installing Composer dependencies'],
                ['key' => 'updb', 'label' => 'Applying database updates'],
                ['key' => 'cim', 'label' => 'Importing configuration'],
                ['key' => 'cr', 'label' => 'Rebuilding Drupal caches'],
                ['key' => 'health', 'label' => 'Running health checks'],
            ]);
            $lockedEnv->update(['status' => 'deploying']);

            return $action;
        });

        if (! $action) {
            $message = 'A deployment is already in progress.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : back()->withErrors(['error' => $message]);
        }

        DeployEnvironmentJob::dispatch($site, $env, $env->branch, $request->user(), 'manual', $action->id)
            ->onQueue('deployments');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Deployment accepted. Progress will appear below.',
                'action_id' => $action->id,
                'status_html' => view('components.live-action-strip', [
                    'action' => $action,
                    'site' => $site,
                    'stateLabel' => 'Deploying',
                ])->render(),
            ]);
        }

        return back()->with('success', 'Deployment queued.');
    }

    /**
     * Manual-deploy envs accumulate queued Deployment rows on each git push.
     * This route releases the queue: newest queued row runs, older ones get cancelled.
     */
    public function releaseQueue(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);
        /** @var Environment $env */
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if (! $env->queuedDeployments()->exists()) {
            return back()->withErrors(['error' => 'No queued deployments to release.']);
        }

        ReleaseDeploymentQueueJob::dispatch($env, $request->user())->onQueue('deployments');

        return back()->with('success', "Queued deployment release for {$env->name}.");
    }

    public function queueStatus(string $slug, string $envSlug): View
    {
        $site = $this->getSiteForUser($slug);
        /** @var Environment $env */
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        $queued = $env->queuedDeployments()->with('triggeredBy')->get();

        return view('environments.partials.deployment-queue', ['site' => $site, 'env' => $env, 'queued' => $queued]);
    }

    public function setDeployMode(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $validated = $request->validate([
            'deploy_mode' => ['required', 'in:auto,manual'],
        ]);

        $env->update(['deploy_mode' => $validated['deploy_mode']]);

        return back()->with('success', "Deploy mode for {$env->name} set to {$validated['deploy_mode']}.");
    }

    private function getSiteForUser(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
