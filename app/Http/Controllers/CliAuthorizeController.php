<?php

namespace App\Http\Controllers;

use App\Models\LocalAccessToken;
use App\Models\User;
use App\Services\CliDeviceAuthService;
use App\Services\LocalAccessTokenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CliAuthorizeController extends Controller
{
    public function __construct(
        private readonly CliDeviceAuthService $devices,
        private readonly LocalAccessTokenService $tokens,
    ) {}

    public function show(Request $request): View
    {
        $code = (string) $request->query('code', '');

        return view('cli.authorize', [
            'code' => $code,
            'pending' => $code !== '' ? $this->devices->pending($code) : null,
            'result' => session('cli_result'),
        ]);
    }

    public function decide(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'decision' => ['required', 'in:approve,deny'],
        ]);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $ok = $validated['decision'] === 'approve'
            ? $this->devices->approve($validated['code'], $user)
            : $this->devices->deny($validated['code']);

        if (! $ok) {
            return redirect()->route('cli.authorize', ['code' => $validated['code']])
                ->withErrors(['code' => 'That code has expired or was already used. Run `lifna login` again.']);
        }

        return redirect()->route('cli.authorize')->with('cli_result', $validated['decision']);
    }

    public function revoke(Request $request, LocalAccessToken $token): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $token->user_id === $user->id && $token->site_id === null, 404);

        $this->tokens->revoke($token);

        return back()->with('success', 'CLI sign-in revoked.');
    }
}
