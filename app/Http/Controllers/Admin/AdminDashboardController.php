<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Action;
use App\Models\Agency;
use App\Models\AgencyDiscountApplication;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\PlatformBackup;
use App\Models\Server;
use App\Models\Site;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\ControlPlaneBackupService;
use Illuminate\Contracts\View\View;

class AdminDashboardController extends Controller
{
    public function __invoke(PlanCatalogue $plans, WorkspaceOverview $workspaces, ControlPlaneBackupService $controlPlaneBackups): View
    {
        $hostBacksUpDatabase = ! $controlPlaneBackups->takesOwnBackups();
        $activeSites = Site::where('billing_status', 'active')->count();
        $monthlyPlans = $plans->billingEnabled() ? $workspaces->monthlyPlans() : null;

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
            'projected_mrr_pence' => $activeSites * (int) config('lifna.base_price_pence', 2500) + ($monthlyPlans['pence'] ?? 0),
            'plans' => $monthlyPlans,
            'failed_backups_24h' => Backup::where('status', 'failed')->where('created_at', '>=', now()->subDay())->count(),
            'unverified_backups' => Backup::where('status', 'complete')->whereNull('verified_at')->count(),
            'control_plane_backup_failed' => ! $hostBacksUpDatabase && PlatformBackup::where('status', 'failed')->where('created_at', '>=', now()->subDay())->exists(),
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
        $recentBackups = Backup::with(['site', 'environment'])
            ->latest('id')->take(10)->get();
        $controlPlaneBackup = $hostBacksUpDatabase ? null : PlatformBackup::latest('id')->first();
        $waitingTickets = SupportTicket::with(['user', 'site'])->whereIn('status', SupportTicket::QUEUES['lifna'])->oldest()->get();
        $serverOrders = Server::awaitingApproval()->with('user')->oldest()->get();
        $pendingDiscounts = AgencyDiscountApplication::with('agency')->where('status', 'pending')->oldest()->get();

        return view('admin.dashboard', ['stats' => $stats, 'recentSites' => $recentSites, 'openTickets' => $openTickets, 'recentUsers' => $recentUsers, 'failedDeploys' => $failedDeploys, 'recentBackups' => $recentBackups, 'controlPlaneBackup' => $controlPlaneBackup, 'hostBacksUpDatabase' => $hostBacksUpDatabase, 'waitingTickets' => $waitingTickets, 'serverOrders' => $serverOrders, 'pendingDiscounts' => $pendingDiscounts]);
    }
}
