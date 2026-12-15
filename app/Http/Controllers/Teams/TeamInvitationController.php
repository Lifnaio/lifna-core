<?php

namespace App\Http\Controllers\Teams;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Services\TeamInvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class TeamInvitationController extends Controller
{
    public function store(Request $request, Team $team, TeamInvitationService $invitations): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(TeamRole::class)],
        ]);

        try {
            $invitation = $invitations->invite($team, $this->signedInUser($request), $data['email'], TeamRole::from($data['role']));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['email' => $e->getMessage()])->withInput();
        }

        return back()->with('success', "Invitation sent to {$invitation->email}.");
    }

    public function resend(Request $request, Team $team, TeamInvitation $invitation, TeamInvitationService $invitations): RedirectResponse
    {
        abort_unless($invitation->team_id === $team->id, 404);
        $invitations->resend($invitation, $this->signedInUser($request));

        return back()->with('success', "Invitation sent to {$invitation->email} again.");
    }

    public function destroy(Request $request, Team $team, TeamInvitation $invitation, TeamInvitationService $invitations): RedirectResponse
    {
        abort_unless($invitation->team_id === $team->id, 404);
        $invitations->revoke($invitation, $this->signedInUser($request));

        return back()->with('success', "Cancelled the invitation to {$invitation->email}.");
    }
}
