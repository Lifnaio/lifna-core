<?php

namespace App\Http\Controllers;

use App\Services\GitHubService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

class GitHubController extends Controller
{
    public function __construct(private readonly GitHubService $github) {}

    public function redirect(Request $request)
    {
        $returnTo = $this->returnRoute($request->query('return_to'));

        if (! $this->github->isConfigured()) {
            return redirect()->route($returnTo)
                ->with('error', 'GitHub is not configured yet.');
        }

        $state = Str::random(40);
        $request->session()->put('github_oauth_state', $state);
        $request->session()->put('github_oauth_return_to', $returnTo);

        return redirect()->away($this->github->authorizationUrl($state));
    }

    public function callback(Request $request)
    {
        $returnTo = $this->returnRoute($request->session()->pull('github_oauth_return_to', 'account.show'));

        if ($request->filled('error')) {
            return redirect()->route($returnTo)
                ->with('error', 'GitHub connection was cancelled.');
        }

        $expectedState = (string) $request->session()->pull('github_oauth_state');
        if (blank($expectedState) || ! hash_equals($expectedState, (string) $request->input('state'))) {
            return redirect()->route($returnTo)
                ->with('error', 'GitHub connection could not be verified. Please try again.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string'],
        ]);

        try {
            $token = $this->github->exchangeCode($validated['code']);
            $githubUser = $this->github->fetchUser($token);
        } catch (RuntimeException $e) {
            return redirect()->route($returnTo)->with('error', $e->getMessage());
        }

        $request->user()->update([
            'github_id' => (string) $githubUser['id'],
            'github_username' => $githubUser['login'],
            'github_token' => $token,
            'github_connected_at' => now(),
        ]);

        return redirect()->route($returnTo)
            ->with('success', 'GitHub connected.');
    }

    public function disconnect(Request $request)
    {
        $request->user()->update([
            'github_id' => null,
            'github_username' => null,
            'github_token' => null,
            'github_connected_at' => null,
        ]);

        return redirect()->route('account.show')
            ->with('success', 'GitHub disconnected.');
    }

    private function returnRoute(?string $route): string
    {
        return in_array($route, ['account.show', 'sites.create'], true) ? $route : 'account.show';
    }
}
