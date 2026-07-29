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

        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if ($env->status === 'deploying') {
            return back()->withErrors(['error' => 'A deployment is already in progress.']);
        }

        // Create the Action up-front so it shows in Recent actions immediately as "queued".
        $action = $recorder->start('deploy', $site, $env, $request->user(), "Deploy {$env->branch} to {$env->name} (queued)");
        $action->update([
            'status' => 'pending',
            'message' => 'Deployment queued.',
            'metadata' => ['branch' => $env->branch],
        ]);

        DeployEnvironmentJob::dispatch($site, $env, $env->branch, $request->user(), 'manual', $action->id)
            ->onQueue('deployments');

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
