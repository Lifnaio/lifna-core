<?php

namespace App\Http\Controllers;

use App\Jobs\ReleaseDeploymentQueueJob;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\DeploymentService;
use App\Services\SelectedEnvironment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeploymentController extends Controller
{
    public function index(Request $request, string $slug, SelectedEnvironment $selected): View
    {
        $site = $this->getSiteForUser($slug);
        // Deployments open on Production, like every other page with the picker; "all" lists every environment.
        $env = $request->query('env') === 'all' ? null : $selected->orProduction($site);
        $environments = $selected->choices($site);
        $query = Deployment::query()->where('site_id', $site->id)->latest();
        if ($env instanceof Environment) {
            $query->where('environment_id', $env->id);
        }
        $deployments = $query
            ->with(['environment', 'triggeredBy'])
            ->paginate(20)
            ->withQueryString();

        $liveActions = Action::query()
            ->where('site_id', $site->id)
            ->where('type', 'deploy')
            ->whereIn('status', ['pending', 'running'])
            ->when($env instanceof Environment, fn ($query) => $query->where('environment_id', $env?->id))
            ->with(['environment', 'user'])
            ->latest('id')
            ->get();
        $replacements = Deployment::query()
            ->where('site_id', $site->id)
            ->whereKey($deployments->getCollection()->map(fn (Deployment $deployment): ?int => $deployment->replacedById())->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        return view('deployments.index', [
            'site' => $site,
            'deployments' => $deployments,
            'environments' => $environments,
            'env' => $env,
            'liveActions' => $liveActions,
            'replacements' => $replacements,
        ]);
    }

    public function show(string $slug, Deployment $deployment, SelectedEnvironment $selected): View
    {
        $site = $this->getSiteForUser($slug);
        abort_unless($deployment->site_id === $site->id, 404);
        $deployment->load(['environment', 'triggeredBy']);
        if ($deployment->environment instanceof Environment) {
            $selected->use($deployment->environment);
        }

        $replacedById = $deployment->replacedById();

        return view('deployments.show', [
            'site' => $site,
            'deployment' => $deployment,
            'action' => $deployment->deployAction(),
            'replacement' => $replacedById === null ? null : Deployment::query()->where('site_id', $site->id)->find($replacedById),
        ]);
    }

    public function log(string $slug, Deployment $deployment): StreamedResponse
    {
        $site = $this->getSiteForUser($slug);
        abort_unless($deployment->site_id === $site->id && filled($deployment->log), 404);

        return response()->streamDownload(
            fn (): int => print ($deployment->log),
            "{$site->slug}-deployment-{$deployment->id}.log",
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    public function deploy(Request $request, string $slug, string $envSlug, DeploymentService $deploymentService)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        /** @var Environment $env */
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $action = $deploymentService->queueUserDeploy($site, $env, $user, 'manual', "Deploy {$env->branch} to {$env->name} (queued)");

        if (! $action instanceof Action) {
            return $this->deployInProgressResponse($request);
        }

        if ($request->expectsJson()) {
            return $this->deployAcceptedResponse($action, $site);
        }

        return back()->with('success', 'Deployment queued.');
    }

    /**
     * Manual-deploy envs accumulate queued Deployment rows on each git push.
     * This route releases the queue: newest queued row runs, older ones get cancelled.
     */
    public function releaseQueue(Request $request, string $slug, string $envSlug, ActionRecorder $recorder)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);
        /** @var Environment $env */
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        if (! $env->queuedDeployments()->exists()) {
            $message = 'No queued deployments to release.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->withErrors(['error' => $message]);
        }

        // Open the Action before dispatching so the progress card can render straight away,
        // rather than only once the worker picks the job up.
        $action = $this->openDeployAction($recorder, $site, $env, $request->user(), "Deploy {$env->branch} to {$env->name} (queue release)");

        if (! $action instanceof Action) {
            return $this->deployInProgressResponse($request);
        }

        ReleaseDeploymentQueueJob::dispatch($env, $request->user(), $action->id)->onQueue('deployments');

        if ($request->expectsJson()) {
            return $this->deployAcceptedResponse($action, $site);
        }

        return back()->with('success', "Queued deployment release for {$env->name}.");
    }

    private function openDeployAction(ActionRecorder $recorder, Site $site, Environment $env, ?User $user, string $title): ?Action
    {
        return DB::transaction(function () use ($recorder, $site, $env, $user, $title): ?Action {
            /** @var Environment $lockedEnv */
            $lockedEnv = Environment::query()->lockForUpdate()->findOrFail($env->id);
            $hasActiveDeployment = $lockedEnv->actions()
                ->where('type', 'deploy')
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasActiveDeployment) {
                return null;
            }

            $action = $recorder->start('deploy', $site, $lockedEnv, $user, $title);
            $action->update([
                'status' => 'pending',
                'message' => 'Deployment accepted and queued.',
                'metadata' => [
                    'branch' => $lockedEnv->branch,
                    'trigger' => 'manual',
                ],
            ]);
            $lockedEnv->update(['status' => 'deploying']);

            return $action;
        });
    }

    private function deployInProgressResponse(Request $request): JsonResponse|RedirectResponse
    {
        $message = 'A deployment is already in progress.';

        return $request->expectsJson()
            ? response()->json(['message' => $message], 409)
            : back()->withErrors(['error' => $message]);
    }

    private function deployAcceptedResponse(Action $action, Site $site): JsonResponse
    {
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

    public function queueStatus(string $slug, string $envSlug): View
    {
        $site = $this->getSiteForUser($slug);
        /** @var Environment $env */
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        $queued = $env->pendingDeployments()->with('triggeredBy')->get();

        $deployInProgress = $env->actions()->where('type', 'deploy')->whereIn('status', ['pending', 'running'])->exists();

        return view('environments.partials.deployment-queue', ['site' => $site, 'env' => $env, 'queued' => $queued, 'deployInProgress' => $deployInProgress]);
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
