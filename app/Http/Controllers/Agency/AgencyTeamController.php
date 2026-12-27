<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use App\Models\AgencyMembership;
use App\Services\AgencyTeamService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AgencyTeamController extends Controller
{
    public function store(Request $request, AgencyTeamService $teamService): RedirectResponse
    {
        $agency = $request->user()->ownedAgency;
        if (! $agency) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ]);

        if ($agency->owner?->email === $validated['email']) {
            return back()->withErrors(['email' => 'The agency owner already has access.']);
        }

        $result = $teamService->addSiteManager($agency, $validated);
        $message = "{$result['user']->email} can now manage agency sites. Seats are billed at £"
            . number_format(config('lifna.agency_seat_price_pence') / 100, 2)
            . ' per user/month.';

        return back()
            ->with($result['stripe_synced'] ? 'success' : 'warning', $result['stripe_synced'] ? $message : $message . ' Stripe billing sync is pending.')
            ->with('temporary_password', $result['temporary_password'])
            ->with('temporary_password_email', $result['user']->email);
    }

    public function destroy(Request $request, AgencyMembership $membership, AgencyTeamService $teamService): RedirectResponse
    {
        $agency = $request->user()->ownedAgency;
        if (! $agency || $membership->agency_id !== $agency->id) {
            abort(403);
        }

        $email = $membership->user->email ?? 'a deleted account';
        $stripeSynced = $teamService->removeMember($agency, $membership);
        $message = "Removed {$email} from the agency team.";

        return back()->with($stripeSynced ? 'success' : 'warning', $stripeSynced ? $message : $message . ' Stripe billing sync is pending.');
    }
}
