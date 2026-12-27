<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\User;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\ServerRevenueReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminRevenueController extends Controller
{
    public function index(Request $request, ServerRevenueReport $report): View
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = isset($data['month'])
            ? CarbonImmutable::createFromFormat('!Y-m', $data['month']) ?: now()->toImmutable()
            : now()->toImmutable()->startOfMonth();
        $rows = $report->forMonth($month);

        return view('admin.revenue.index', [
            'month' => $month->startOfMonth(),
            'rows' => $rows,
            'totals' => [
                'server_cost_pence' => array_sum(array_column($rows, 'server_cost_pence')),
                'management_fee_pence' => array_sum(array_column($rows, 'management_fee_pence')),
                'cover_pence' => array_sum(array_column($rows, 'cover_pence')),
                'subtotal_pence' => array_sum(array_column($rows, 'subtotal_pence')),
            ],
            'defaults' => FeeTerms::defaults(),
            'coverOffered' => FeeTerms::coverOffered(),
            'coveredServers' => Server::with('user')->where('cover_enabled', true)->whereNull('revoked_at')->orderBy('name')->get(),
        ]);
    }

    public function updateTerms(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'management_fee_percent' => ['nullable', 'numeric', 'between:0,100'],
            'management_fee_minimum' => ['nullable', 'numeric', 'between:0,10000'],
            'cover_margin_percent' => ['nullable', 'numeric', 'between:0,500'],
        ]);

        $user->forceFill([
            'management_fee_percent' => $data['management_fee_percent'] ?? null,
            'management_fee_minimum_pence' => isset($data['management_fee_minimum']) ? (int) round((float) $data['management_fee_minimum'] * 100) : null,
            // The form leaves this out while cover isn't offered, which must not clear what was agreed.
            ...$request->has('cover_margin_percent') ? ['cover_margin_percent' => $data['cover_margin_percent'] ?? null] : [],
        ])->save();

        return back()->with('success', "Saved {$user->name}'s terms. They apply from their next invoice.");
    }
}
