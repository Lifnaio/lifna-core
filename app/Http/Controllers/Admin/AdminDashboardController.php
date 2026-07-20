<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Action;
use App\Models\Agency;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SupportTicket;
use App\Models\User;

class AdminDashboardController extends Controller
{
    public function __invoke()
    {
        $activeSites = Site::where('billing_status', 'active')->count();

        $stats = [
            'total_users' => User::count(),
            'total_sites' => Site::count(),
            'active_sites' => $activeSites,
            'total_agencies' => Agency::count(),
            'open_tickets' => SupportTicket::whereIn('status', ['open', 'in_progress', 'waiting_user'])->count(),
            'recent_deploys' => Deployment::where('created_at', '>=', now()->subDay())->count(),
            'failed_deploys_24h' => Action::where('type', 'deploy')
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subDay())
                ->count(),
            'projected_mrr_pence' => $activeSites * (int) config('lifna.base_price_pence', 2500),
        ];

        $recentSites = Site::with('user')->latest()->take(10)->get();
        $openTickets = SupportTicket::with(['user', 'site'])
            ->whereIn('status', ['open', 'in_progress', 'waiting_user'])
            ->latest()->take(10)->get();
        $recentUsers = User::latest()->take(10)->get();
        $failedDeploys = Action::with(['site', 'environment', 'user'])
            ->where('type', 'deploy')->where('status', 'failed')
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')->take(10)->get();

        return view('admin.dashboard', ['stats' => $stats, 'recentSites' => $recentSites, 'openTickets' => $openTickets, 'recentUsers' => $recentUsers, 'failedDeploys' => $failedDeploys]);
    }
}
