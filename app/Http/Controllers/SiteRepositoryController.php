<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\RepositoryConnectionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SiteRepositoryController extends Controller
{
    public function __construct(private readonly RepositoryConnectionService $connections) {}

    public function store(Request $request, string $slug): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $validated = $request->validate([
            'github_repository' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/'],
        ], [
            'github_repository.required' => 'Choose a GitHub repository.',
            'github_repository.regex' => 'Choose a repository from the list, written as owner/name.',
        ]);

        $settings = route('sites.settings', [$site->slug, 'tab' => 'build']) . '#repository';

        try {
            $this->connections->connectGitHub($site, $this->signedInUser($request), $validated['github_repository']);
        } catch (RuntimeException $e) {
            return redirect()->to($settings)->withInput()->withErrors(['github_repository' => $e->getMessage()]);
        }

        return redirect()->to($settings)
            ->with('success', "Connecting {$validated['github_repository']}. This usually takes a minute or two.");
    }
}
