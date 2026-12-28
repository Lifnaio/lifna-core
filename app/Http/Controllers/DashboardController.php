<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\SupportTicket;
use App\Services\CurrentTeam;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CurrentTeam $currentTeam): View
    {
        $user = $this->signedInUser($request);
        $sites = $currentTeam->sites($user)
            ->with(['environments', 'currentUsage'])
            ->withCount(['environments', 'deployments', 'queuedDeployments', 'openPilotTasks'])
            ->latest()
            ->get();

        $siteIds = $sites->pluck('id');
        $recentActions = Action::query()->whereIn('site_id', $siteIds)
            ->with(['site', 'environment'])->latest()->limit(5)->get();

        $agencyData = null;
        if ($user->isAgency()) {
            $agency = $user->ownedAgency()->with(['sites', 'payoutLedger'])->first()
                ?? $user->agencies()->with(['sites', 'payoutLedger'])->first();
            if ($agency) {
                $agencyData = [
                    'agency' => $agency,
                    'active_sites' => $agency->activePayingSites()->count(),
                    'total_sites' => $agency->sites()->count(),
                    'payout_balance' => $agency->payout_balance,
                ];
            }
        }

        $pendingUpdates = $currentTeam->sites($user)
            ->join('pilot_tasks', 'sites.id', '=', 'pilot_tasks.site_id')
            ->whereIn('pilot_tasks.state', ['ready_for_review', 'needs_review'])
            ->count();

        $stats = [
            'total_sites' => $sites->count(),
            'active_sites' => $sites->where('status', 'active')->count(),
            'failed_deploys_24h' => Action::query()
                ->whereIn('site_id', $siteIds)
                ->where('type', 'deploy')
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subDay())
                ->count(),
            'pending_updates' => $pendingUpdates,
            'open_tickets' => SupportTicket::query()
                ->where('user_id', $user->id)
                ->whereIn('status', ['open', 'in_progress', 'waiting_user'])
                ->count(),
            'projected_mrr_pence' => $sites->where('billing_status', 'active')->count()
                * (int) config('lifna.base_price_pence', 2500),
        ];

        return view('dashboard.index', ['sites' => $sites, 'agencyData' => $agencyData, 'pendingUpdates' => $pendingUpdates, 'stats' => $stats, 'recentActions' => $recentActions]);
    }
}
