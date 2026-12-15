<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Models\TeamInvitation;
use App\Services\CurrentTeam;
use App\Services\TeamInvitationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class AcceptTeamInvitationController extends Controller
{
    public function show(Request $request, string $token): View
    {
        $invitation = TeamInvitation::findPendingByToken($token);

        return view('teams.invitation', [
            'invitation' => $invitation?->load('team', 'inviter'),
            'token' => $token,
            'emailMatches' => $invitation && mb_strtolower((string) $this->signedInUser($request)->email) === $invitation->email,
        ]);
    }

    public function accept(Request $request, string $token, TeamInvitationService $invitations, CurrentTeam $currentTeam): RedirectResponse
    {
        $invitation = TeamInvitation::findPendingByToken($token);
        abort_unless($invitation instanceof TeamInvitation, 404);

        try {
            $team = $invitations->accept($invitation, $this->signedInUser($request));
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['invitation' => $e->getMessage()]);
        }

        $currentTeam->switch($this->signedInUser($request), $team);

        return redirect()->route('sites.index')->with('success', "Welcome to {$team->name}.");
    }
}
