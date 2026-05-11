<?php

namespace App\Http\Controllers;

use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Services\SecurityUpdateService;
use Illuminate\Http\Request;

class SecurityUpdateController extends Controller
{
    public function __construct(private readonly SecurityUpdateService $updateService) {}

    public function index(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $runs = $site->securityUpdateRuns()
            ->with(['packages', 'approval.reviewer'])
            ->paginate(10);

        $environments = $site->environments()->whereIn('type', ['production', 'development'])->get();

        return view('security-updates.index', compact('site', 'runs', 'environments'));
    }

    public function show(string $slug, SecurityUpdateRun $run)
    {
        $site = $this->getSiteForUser($slug);
        $run->load(['packages', 'approval.reviewer', 'updateEnvironment']);

        return view('security-updates.show', compact('site', 'run'));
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
            'packages'      => ['required', 'array', 'min:1'],
            'packages.*'    => ['integer'],
            'source_branch' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->updateService->applyUpdates($run, $validated['packages'], $validated['source_branch']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Update job queued — a test environment will be built and you\'ll be notified when it\'s ready to review.');
    }

    public function updateSettings(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'auto_security_updates' => ['boolean'],
            'update_policy' => ['required', 'string', 'in:security,stable,rc'],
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
