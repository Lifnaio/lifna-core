<?php

namespace App\Http\Controllers;

use App\Models\Agency;
use App\Models\ClientTask;
use App\Models\Site;
use App\Services\ClientTaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteClientTaskController extends Controller
{
    public function index(Request $request, string $slug): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        $currentTasks = $site->clientTasks()
            ->with(['site', 'environment', 'creator', 'approver'])
            ->whereNull('archived_at')
            ->where('status', '!=', 'archived')
            ->latest()
            ->get();

        $archivedTasks = $site->clientTasks()
            ->with(['site', 'environment', 'creator', 'approver'])
            ->where(function ($query): void {
                $query->whereNotNull('archived_at')
                    ->orWhere('status', 'archived');
            })
            ->latest('archived_at')
            ->latest()
            ->get();

        return view('agency.tasks.index', [
            'agency' => $site->agency,
            'siteContext' => $site,
            'sites' => collect([$site]),
            'currentTasks' => $currentTasks,
            'archivedTasks' => $archivedTasks,
            'activeTab' => $request->query('tab', 'current'),
        ]);
    }

    public function store(Request $request, string $slug, ClientTaskService $tasks): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);

        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        /** @var Agency|null $agency */
        $agency = $site->agency;
        if (! $agency) {
            return back()->withInput()->withErrors(['site' => 'Client task automation needs this site to be linked to an agency first.']);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'prompt' => ['required', 'string', 'max:12000'],
            'generated_tasks' => ['nullable', 'string', 'max:30000'],
            'client_can_approve' => ['nullable', 'boolean'],
        ]);

        try {
            $tasks->createFromPrompt($agency, $user, $site, $validated);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['prompt' => $e->getMessage()]);
        }

        return redirect()->route('sites.tasks.index', $site->slug)->with('success', 'Task created with a draft environment ready to spin up.');
    }

    public function spinUp(Request $request, string $slug, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        $site = $this->siteTask($slug, $task);
        $this->authorize('update', $site);

        $user = $request->user();
        abort_if($user === null, 403);

        $tasks->spinUpDraftEnvironment($task, $user);

        return back()->with('success', 'Draft environment queued for provisioning.');
    }

    public function approve(Request $request, string $slug, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        $site = $this->siteTask($slug, $task);
        $this->authorize('deploy', $site);

        $user = $request->user();
        abort_if($user === null, 403);

        try {
            $tasks->approveAndMerge($task, $user);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['approval' => $e->getMessage()]);
        }

        return back()->with('success', 'Task approved, merged, and deployed.');
    }

    public function archive(string $slug, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        $site = $this->siteTask($slug, $task);
        $this->authorize('update', $site);

        $tasks->archive($task);

        return back()->with('success', 'Task archived.');
    }

    private function siteTask(string $slug, ClientTask $task): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        abort_if((int) $task->site_id !== (int) $site->id, 404);

        return $site;
    }
}
