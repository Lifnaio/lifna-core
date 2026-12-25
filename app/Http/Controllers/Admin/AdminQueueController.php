<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\JobStoppedException;
use App\Http\Controllers\Controller;
use App\Models\PodJob;
use App\Models\User;
use App\Services\QueueBacklog;
use App\Services\QueueJobStopper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class AdminQueueController extends Controller
{
    public function index(QueueBacklog $backlog, QueueJobStopper $stopper): View
    {
        try {
            $jobs = $backlog->jobs();
        } catch (\Throwable $e) {
            Log::warning('[QUEUE] Could not list the queue', ['error' => $e->getMessage()]);
            $jobs = null;
        }
        $taken = array_filter($jobs ?? [], fn (array $job): bool => $job['state'] === 'taken');

        return view('admin.queue', [
            'readable' => $jobs !== null,
            'taken' => $taken,
            'waiting' => array_filter($jobs ?? [], fn (array $job): bool => $job['state'] !== 'taken'),
            'stops' => array_map($stopper->status(...), array_combine(array_column($taken, 'uuid'), array_column($taken, 'uuid'))),
            'podJobs' => $backlog->podJobs(),
        ]);
    }

    public function stop(Request $request, string $uuid, QueueJobStopper $stopper): RedirectResponse
    {
        return $this->attempt($request, fn (User $admin): string => $stopper->stop($uuid, $admin));
    }

    public function stopPodJob(Request $request, PodJob $podJob, QueueJobStopper $stopper): RedirectResponse
    {
        return $this->attempt($request, fn (User $admin): string => $stopper->stopPodJob($podJob, $admin));
    }

    /** @param callable(User): string $stop */
    private function attempt(Request $request, callable $stop): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        try {
            return redirect()->route('admin.queue')->with('success', $stop($admin));
        } catch (JobStoppedException $e) {
            return redirect()->route('admin.queue')->with('error', $e->getMessage());
        }
    }
}
