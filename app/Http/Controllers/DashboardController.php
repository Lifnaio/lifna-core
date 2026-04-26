<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $sites = $user->sites()
            ->with(['environments', 'currentUsage'])
            ->withCount(['environments', 'deployments'])
            ->latest()
            ->get();

        $agencyData = null;
        if ($user->isAgency()) {
            $agency = $user->ownedAgency()->with(['sites', 'payoutLedger'])->first();
            if ($agency) {
                $agencyData = [
                    'agency' => $agency,
                    'active_sites' => $agency->activePayingSites()->count(),
                    'total_sites' => $agency->sites()->count(),
                    'payout_balance' => $agency->payout_balance,
                ];
            }
        }

        $pendingUpdates = $user->sites()
            ->join('security_update_runs', 'sites.id', '=', 'security_update_runs.site_id')
            ->where('security_update_runs.status', 'awaiting_approval')
            ->select('sites.id', 'sites.name', 'sites.slug')
            ->count();

        return view('dashboard.index', compact('sites', 'agencyData', 'pendingUpdates'));
    }
}
