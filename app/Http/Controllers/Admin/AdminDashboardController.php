<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SupportTicket;
use App\Models\User;

class AdminDashboardController extends Controller
{
    public function __invoke()
    {
        $stats = [
            'total_users' => User::count(),
            'total_sites' => Site::count(),
            'active_sites' => Site::where('billing_status', 'active')->count(),
            'total_agencies' => Agency::count(),
            'open_tickets' => SupportTicket::where('status', 'open')->count(),
            'recent_deploys' => Deployment::where('created_at', '>=', now()->subDay())->count(),
        ];

        $recentSites = Site::with('user')->latest()->take(10)->get();
        $openTickets = SupportTicket::with(['user', 'site'])->where('status', 'open')->latest()->take(10)->get();
        $recentUsers = User::latest()->take(10)->get();

        return view('admin.dashboard', compact('stats', 'recentSites', 'openTickets', 'recentUsers'));
    }
}
