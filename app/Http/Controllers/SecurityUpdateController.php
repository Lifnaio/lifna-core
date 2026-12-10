<?php

namespace App\Http\Controllers;

use App\Enums\PilotTaskState;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Services\PilotEnvironmentService;
use App\Services\PilotSecurityService;
use App\Services\PilotSecurityStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SecurityUpdateController extends Controller
{
    public function index(Request $request, string $slug, PilotSecurityStatus $statuses): View|JsonResponse
    {
        $site = $this->site($slug);
        $closed = [PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::Resolved];
        $openTasks = $site->pilotTasks()->whereNotIn('state', $closed)->with(['finding', 'findings', 'events'])->get();
        $auditPending = $statuses->auditPending($site);
        $signature = sha1(json_encode([$auditPending, $openTasks->map(fn (PilotTask $task): array => [$task->id, $task->state->value])->all()]) ?: '');

        if ($request->wantsJson()) {
            return response()->json(['audit_pending' => $auditPending, 'signature' => $signature]);
        }

        $latestAudit = $site->securityAudits()->whereNotNull('completed_at')->first();
        $history = $site->pilotTasks()->whereIn('state', $closed)->with(['finding', 'findings'])->paginate(10, pageName: 'history');
        $events = $site->pilotEvents()->limit(30)->get();

        return view('security-updates.index', [
            'site' => $site,
            'status' => $statuses->summarise($site, $openTasks, $latestAudit, $auditPending),
            'openTasks' => $openTasks,
            'history' => $history,
            'latestAudit' => $latestAudit,
            'auditPending' => $auditPending,
            'pollSignature' => $signature,
            'events' => $events,
        ]);
    }

    public function show(Request $request, string $slug, PilotTask $task): View|JsonResponse
    {
        $site = $this->site($slug);
        abort_unless($task->site_id === $site->id, 404);

        if ($request->wantsJson()) {
            $latest = $task->events()->latest('id')->first();

            return response()->json([
                'state' => $task->state->value,
                'in_progress' => $task->isInProgress(),
                'latest_event' => $latest ? ['message' => $latest->message, 'at' => $latest->created_at?->toIso8601String()] : null,
            ]);
        }

        return view('security-updates.show', ['site' => $site, 'task' => $task->load(['finding', 'findings', 'environment', 'validations', 'events'])]);
    }

    public function checkNow(string $slug): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);

        if (! $site->pilot_security_updates_enabled) {
            return back()->withErrors(['pilot' => 'Enable Pilot Security Updates before running an audit.']);
        }

        app(PilotSecurityService::class)->queueAudit($site, auth()->user());

        return back()->with('success', 'Pilot security audit queued. This page updates when it finishes.');
    }

    public function updateSettings(Request $request, string $slug): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        $enabled = $request->boolean('pilot_security_updates_enabled');
        $site->update(['pilot_security_updates_enabled' => $enabled]);
        $user = $request->user();
        PilotEvent::create([
            'site_id' => $site->id,
            'type' => $enabled ? 'feature_enabled' : 'feature_disabled',
            'status' => $enabled ? 'enabled' : 'disabled',
            'message' => 'Pilot Security Updates ' . ($enabled ? 'enabled.' : 'disabled.'),
            'metadata' => ['user_id' => $user?->id],
        ]);

        return back()->with('success', 'Pilot Security Updates setting saved.');
    }

    public function startPreview(Request $request, string $slug, PilotTask $task): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        abort_unless($task->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        app(PilotEnvironmentService::class)->queueStart($task, $user);

        return back()->with('success', 'Pilot preview startup queued.');
    }

    public function cancel(Request $request, string $slug, PilotTask $task, PilotSecurityService $pilot): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        abort_unless($task->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $pilot->cancel($task, $user);

        return back()->with('success', "Pilot run #{$task->id} cancelled.");
    }

    public function rerun(Request $request, string $slug, PilotTask $task, PilotSecurityService $pilot): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        abort_unless($task->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $replacement = $pilot->rerun($task, $user);

        return redirect()->route('security-updates.show', [$site->slug, $replacement])->with('success', "Pilot run #{$replacement->id} started to retry run #{$task->id}.");
    }

    private function site(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
