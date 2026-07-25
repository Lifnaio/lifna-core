<?php

namespace App\Http\Controllers;

use App\Models\ClientTask;
use App\Services\ClientTaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClientTaskApprovalController extends Controller
{
    public function __invoke(Request $request, ClientTask $task, ClientTaskService $tasks): RedirectResponse
    {
        abort_unless($task->client_can_approve, 403);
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
}
