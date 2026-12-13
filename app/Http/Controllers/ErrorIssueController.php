<?php

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\Site;
use App\Services\ErrorTrackingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ErrorIssueController extends Controller
{
    public function __construct(private readonly ErrorTrackingService $errors) {}

    public function index(Request $request, string $slug, string $envSlug): View
    {
        [$site, $env] = $this->resolve($slug, $envSlug);

        $status = $request->string('status', ErrorIssue::STATUS_OPEN)->toString();
        $status = in_array($status, [...ErrorIssue::STATUSES, 'all'], true) ? $status : ErrorIssue::STATUS_OPEN;

        $issues = $env->errorIssues()
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderByDesc('last_seen_at')
            ->paginate(25)
            ->withQueryString();

        return view('environments.issues', [
            'site' => $site,
            'env' => $env,
            'issues' => $issues,
            'status' => $status,
            'counts' => $env->errorIssues()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(string $slug, string $envSlug, int $issue): View
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $issue = $env->errorIssues()->findOrFail($issue);
        $dayAgo = now()->subDay();

        return view('environments.issue', [
            'site' => $site,
            'env' => $env,
            'issue' => $issue,
            'frames' => $issue->stackFrames(),
            'occurrencesLastDay' => $issue->occurrencesSince($dayAgo),
            'impactedUsers' => $issue->impactedUsers(),
            'impactedUsersLastDay' => $issue->impactedUsers($dayAgo),
            'recentEvents' => $issue->events()->latest('created_at')->limit(10)->get(),
        ]);
    }

    public function update(Request $request, string $slug, string $envSlug, int $issue): RedirectResponse
    {
        [, $env] = $this->resolve($slug, $envSlug);
        $issue = $env->errorIssues()->findOrFail($issue);

        $request->validate(['status' => ['required', Rule::in(ErrorIssue::STATUSES)]]);
        $status = $request->string('status')->toString();

        $issue->forceFill([
            'status' => $status,
            'resolved_at' => $status === ErrorIssue::STATUS_RESOLVED ? now() : null,
        ])->save();

        $labels = [
            ErrorIssue::STATUS_OPEN => 'Issue reopened.',
            ErrorIssue::STATUS_RESOLVED => 'Issue resolved. You will be emailed if it happens again.',
            ErrorIssue::STATUS_IGNORED => 'Issue ignored. New occurrences are still counted.',
        ];

        return back()->with('success', $labels[$status] ?? 'Issue updated.');
    }

    /** @return array{0: Site, 1: Environment} */
    private function resolve(string $slug, string $envSlug): array
    {
        if (! $this->errors->enabled()) {
            abort(404);
        }

        $site = Site::where('slug', $slug)->firstOrFail();
        // Stack traces show source code and request paths, so match the Drupal logs gate.
        $this->authorize('update', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        return [$site, $env];
    }
}
