<?php

namespace App\Http\Controllers;

use App\Jobs\SecurityUpdateCheckJob;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Services\PilotEnvironmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SecurityUpdateController extends Controller
{
    public function index(string $slug): View
    {
        $site = $this->site($slug);
        $tasks = $site->pilotTasks()->with(['finding', 'findings', 'environment', 'validations'])->paginate(10);
        $events = $site->pilotEvents()->with('task')->limit(30)->get();

        return view('security-updates.index', ['site' => $site, 'tasks' => $tasks, 'events' => $events]);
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

        SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');

        return back()->with('success', 'Pilot security audit queued.');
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

    private function site(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
