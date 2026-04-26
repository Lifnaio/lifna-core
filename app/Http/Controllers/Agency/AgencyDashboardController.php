<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AgencyDashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $agency = $user->ownedAgency()->with([
            'sites.currentUsage',
            'members',
            'payoutLedger' => fn ($q) => $q->latest()->take(10),
            'discountApplications',
        ])->firstOrFail();

        $stats = [
            'total_sites' => $agency->sites()->count(),
            'active_sites' => $agency->activePayingSites()->count(),
            'total_members' => $agency->members()->count(),
            'payout_balance' => $agency->payout_balance,
        ];

        return view('agency.dashboard', compact('agency', 'stats'));
    }
}
