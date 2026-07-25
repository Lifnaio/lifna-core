<?php

namespace App\Http\Controllers;

use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Services\SecurityUpdateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SecurityUpdateController extends Controller
{
    public function __construct(private readonly SecurityUpdateService $updateService) {}

    public function index(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $runs = $site->securityUpdateRuns()
            ->with(['packages', 'approval.reviewer', 'updateEnvironment'])
            ->paginate(10);

        $environments = $site->environments()->whereIn('type', ['production', 'development'])->get();

        return view('security-updates.index', ['site' => $site, 'runs' => $runs, 'environments' => $environments]);
    }

    public function checkNow(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $run = $this->updateService->checkAndCreateRun($site);

        return redirect()
            ->route('security-updates.index', $site->slug)
            ->with($run->status === 'failed' ? 'error' : 'success', $run->status === 'no_updates'
                ? 'Update check complete. No Drupal package updates were found.'
                : 'Update check complete. Review the packages and create a test site.');
    }

    public function show(string $slug, SecurityUpdateRun $run)
    {
        $site = $this->getSiteForUser($slug);
        $run->load(['packages', 'approval.reviewer', 'updateEnvironment']);

        return view('security-updates.show', ['site' => $site, 'run' => $run]);
    }

    public function approve(Request $request, string $slug, SecurityUpdateRun $run)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->updateService->approve($run, $request->user(), $validated['notes'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Security update approved and deployment started.');
    }

    public function applyUpdates(Request $request, string $slug, SecurityUpdateRun $run)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        $validated = $request->validate([
            'packages' => ['required', 'array', 'min:1'],
            'packages.*' => ['integer'],
            'source_branch' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->updateService->applyUpdates($run, $validated['packages'], $validated['source_branch']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Test site is being prepared. Review it before applying the updates to main.');
    }

    public function retry(Request $request, string $slug, SecurityUpdateRun $run): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        try {
            $this->updateService->retry($run);
        } catch (\Throwable $e) {
            Log::error('Site update retry failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Retry started. Lifna is preparing a fresh test site.');
    }

    public function updateSettings(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'auto_security_updates' => ['boolean'],
            'update_policy' => ['required', 'string', 'in:security,stable'],
        ]);

        $site->update([
            'auto_security_updates' => $validated['auto_security_updates'] ?? false,
            'update_policy' => $validated['update_policy'],
        ]);

        return back()->with('success', 'Update settings saved.');
    }

    public function reject(Request $request, string $slug, SecurityUpdateRun $run)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->updateService->reject($run, $request->user(), $validated['notes'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Security update rejected.');
    }

    private function getSiteForUser(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
