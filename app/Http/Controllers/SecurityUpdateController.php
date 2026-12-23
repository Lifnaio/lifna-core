<?php

namespace App\Http\Controllers;

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Services\EndOfLifeService;
use App\Services\PilotEnvironmentService;
use App\Services\PilotSecurityService;
use App\Services\PilotSecurityStatus;
use App\Services\SecurityPackageSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SecurityUpdateController extends Controller
{
    public function index(Request $request, string $slug, PilotSecurityStatus $statuses, EndOfLifeService $endOfLife, PilotSecurityService $pilot, SecurityPackageSummary $packages): View|JsonResponse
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
        $findings = $site->securityFindings()->where('status', 'actionable')->get()
            ->sortByDesc(fn (SecurityFinding $finding): int => $finding->severityRank())
            ->map(fn (SecurityFinding $finding): array => ['finding' => $finding, 'task' => $pilot->coveringTask($site, $finding)])
            ->values();
        $javascriptAudit = $site->securityAudits()->where(fn ($query) => $query->whereNotNull('javascript_result')->orWhereNotNull('javascript_failure'))->first();
        $runtimes = $site->auditableEnvironments()->get()
            ->sortBy(fn (Environment $environment): string => ($environment->type === 'production' ? '0' : '1') . $environment->name)
            ->map(fn (Environment $environment): array => ['environment' => $environment, 'checks' => $endOfLife->forEnvironment($environment)])
            ->values();

        return view('security-updates.index', [
            'site' => $site,
            'status' => $statuses->summarise($site, $openTasks, $latestAudit, $auditPending),
            'openTasks' => $openTasks,
            'history' => $history,
            'latestAudit' => $latestAudit,
            'auditPending' => $auditPending,
            'pollSignature' => $signature,
            'events' => $events,
            'javascriptAudit' => $javascriptAudit,
            'findings' => $findings,
            'packages' => $packages->rows(
                $findings->map(fn (array $row): SecurityFinding => $row['finding']),
                $findings->mapWithKeys(fn (array $row): array => [$row['finding']->id => $row['task']?->id])->all(),
            ),
            'severityMix' => $packages->mix($findings->map(fn (array $row): SecurityFinding => $row['finding'])),
            'runtimes' => $runtimes,
            'summary' => [
                'advisories' => $site->securityFindings()->where('status', 'actionable')->count(),
                'waiting' => $openTasks->filter(fn (PilotTask $task): bool => in_array($task->state, [PilotTaskState::ReadyForReview, PilotTaskState::NeedsReview], true))->count(),
                'running' => $openTasks->filter(fn (PilotTask $task): bool => $task->isInProgress())->count(),
                'audited' => $latestAudit?->completed_at,
            ],
        ]);
    }

    public function show(Request $request, SecurityPackageSummary $packages, string $slug, PilotTask $task): View|JsonResponse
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

        $task->load(['finding', 'findings', 'environment', 'validations', 'events']);

        return view('security-updates.show', [
            'site' => $site,
            'task' => $task,
            'packages' => $packages->rows($task->advisoryFindings()),
            'severityMix' => $packages->mix($task->advisoryFindings()),
        ]);
    }

    public function checkNow(string $slug): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);

        if (! $site->pilot_security_updates_enabled) {
            return back()->withErrors(['pilot' => 'Turn on security updates before running an audit.']);
        }

        app(PilotSecurityService::class)->queueAudit($site, auth()->user());

        return back()->with('success', 'Security audit queued. This page updates when it finishes.');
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
            'message' => 'Security updates ' . ($enabled ? 'turned on.' : 'turned off.'),
            'metadata' => ['user_id' => $user?->id],
        ]);

        return back()->with('success', 'Security updates setting saved.');
    }

    public function startPreview(Request $request, string $slug, PilotTask $task): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        abort_unless($task->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        app(PilotEnvironmentService::class)->queueStart($task, $user);

        return back()->with('success', 'Preview startup queued.');
    }

    public function cancel(Request $request, string $slug, PilotTask $task, PilotSecurityService $pilot): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        abort_unless($task->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $pilot->cancel($task, $user);

        return back()->with('success', "Security update run #{$task->id} cancelled.");
    }

    public function rerun(Request $request, string $slug, PilotTask $task, PilotSecurityService $pilot): RedirectResponse
    {
        $site = $this->site($slug);
        $this->authorize('update', $site);
        abort_unless($task->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $replacement = $pilot->rerun($task, $user);

        return redirect()->route('security-updates.show', [$site->slug, $replacement])->with('success', "Security update run #{$replacement->id} started to retry run #{$task->id}.");
    }

    private function site(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
