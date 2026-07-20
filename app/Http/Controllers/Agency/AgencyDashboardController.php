<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AgencyDashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $agency = $user->ownedAgency()->first() ?? $user->agencies()->firstOrFail();
        $agency->load([
            'sites.currentUsage',
            'memberships.user',
            'payoutLedger' => fn ($q) => $q->latest()->take(10),
            'discountApplications',
        ]);

        $canManageTeam = $agency->owner_id === $user->id;
        $billableSeats = $agency->billableTeamSeatCount();

        $stats = [
            'total_sites' => $agency->sites()->count(),
            'active_sites' => $agency->activePayingSites()->count(),
            'total_members' => $billableSeats + 1,
            'billable_seats' => $billableSeats,
            'payout_balance' => $agency->payout_balance,
        ];

        return view('agency.dashboard', ['agency' => $agency, 'stats' => $stats, 'canManageTeam' => $canManageTeam]);
    }
}
