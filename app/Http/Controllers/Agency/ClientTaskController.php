<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use App\Models\ClientTask;
use App\Models\Site;
use App\Services\ClientTaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ClientTaskController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null, 403);

        $agency = $user->primaryAgency();
        abort_if($agency === null, 404);

        $sites = $agency->sites()->orderBy('name')->get();

        $currentTasks = $agency->clientTasks()
            ->with(['site', 'environment', 'creator', 'approver'])
            ->whereNull('archived_at')
            ->where('status', '!=', 'archived')
            ->latest()
            ->get();

        $archivedTasks = $agency->clientTasks()
            ->with(['site', 'environment', 'creator', 'approver'])
            ->where(function ($query): void {
                $query->whereNotNull('archived_at')
                    ->orWhere('status', 'archived');
            })
            ->latest('archived_at')
            ->latest()
            ->get();

        return view('agency.tasks.index', [
            'agency' => $agency,
            'sites' => $sites,
            'currentTasks' => $currentTasks,
            'archivedTasks' => $archivedTasks,
            'activeTab' => $request->query('tab') === 'new' && ! config('lifna.features.client_access') ? 'current' : $request->query('tab', 'current'),
        ]);
    }

    public function store(Request $request, ClientTaskService $tasks): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);

        $agency = $user->primaryAgency();
        abort_if($agency === null, 404);

        $validated = $request->validate([
            'site_id' => ['required', 'integer', 'exists:sites,id'],
            'title' => ['required', 'string', 'max:160'],
            'prompt' => ['required', 'string', 'max:12000'],
            'generated_tasks' => ['nullable', 'string', 'max:30000'],
            'client_can_approve' => ['nullable', 'boolean'],
        ]);

        /** @var Site $site */
        $site = Site::where('agency_id', $agency->id)->findOrFail($validated['site_id']);
        $this->authorize('update', $site);

        try {
            $tasks->createFromPrompt($agency, $user, $site, $validated);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['prompt' => $e->getMessage()]);
        }

        return redirect()->route('agency.tasks.index')->with('success', 'Task created with a draft environment ready to spin up.');
    }

    public function spinUp(Request $request, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        $this->assertTaskBelongsToUserAgency($request, $task);
        $this->authorize('update', $task->site);

        $user = $request->user();
        abort_if($user === null, 403);

        $tasks->spinUpDraftEnvironment($task, $user);

        return back()->with('success', 'Draft environment queued for provisioning.');
    }

    public function approve(Request $request, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        $this->assertTaskBelongsToUserAgency($request, $task);
        $this->authorize('deploy', $task->site);

        $user = $request->user();
        abort_if($user === null, 403);

        try {
            $tasks->approveAndMerge($task, $user);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['approval' => $e->getMessage()]);
        }

        return back()->with('success', 'Task approved, merged, and deployed.');
    }

    public function archive(Request $request, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        $this->assertTaskBelongsToUserAgency($request, $task);
        $this->authorize('update', $task->site);

        $tasks->archive($task);

        return back()->with('success', 'Task archived.');
    }

    private function assertTaskBelongsToUserAgency(Request $request, ClientTask $task): void
    {
        $user = $request->user();
        abort_if($user === null, 403);

        $agency = $user->primaryAgency();
        abort_if($agency === null || (int) $task->agency_id !== (int) $agency->id, 404);
    }
}
