<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\ServerInvoice;
use App\Models\User;
use Carbon\CarbonImmutable;

class ServerRevenueReport
{
    public function __construct(private readonly ServerInvoiceService $invoices) {}

    /**
     * Each customer's dedicated server revenue for a month, ex VAT. Sent invoices are read as they were
     * raised; anything not yet sent is worked out now, so the current month shows as a projection.
     *
     * @return list<array{user: User, terms: FeeTerms, negotiated: bool, servers: int, server_cost_pence: int, management_fee_pence: int, minimum_lines: int, cover_pence: int, subtotal_pence: int, status: string}>
     */
    public function forMonth(CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $sent = ServerInvoice::with('lines')->whereDate('period_start', $start->toDateString())->where('status', '!=', 'draft')->get()->groupBy('user_id');
        $userIds = $this->invoices->customersBilledIn($start)->merge($sent->keys())->unique();

        $rows = [];
        foreach (User::whereIn('id', $userIds)->orderBy('name')->get() as $user) {
            $invoices = $sent->get($user->id);
            $totals = $invoices !== null
                ? [
                    'server_cost_pence' => $invoices->reduce(fn (int $sum, ServerInvoice $invoice): int => $sum + $invoice->server_cost_pence, 0),
                    'management_fee_pence' => $invoices->reduce(fn (int $sum, ServerInvoice $invoice): int => $sum + $invoice->management_fee_pence, 0),
                    'cover_pence' => $invoices->reduce(fn (int $sum, ServerInvoice $invoice): int => $sum + $invoice->cover_pence, 0),
                    'subtotal_pence' => $invoices->reduce(fn (int $sum, ServerInvoice $invoice): int => $sum + $invoice->subtotal_pence, 0),
                    'lines' => $invoices->flatMap(fn (ServerInvoice $invoice) => $invoice->lines)->all(),
                ]
                : $this->invoices->calculate($user, $start);
            if ($totals['lines'] === []) {
                continue;
            }
            $servers = [];
            $minimumLines = 0;
            foreach ($totals['lines'] as $line) {
                $server = $line['server_id'] ?? $line['server_name'];
                $servers[is_scalar($server) ? (string) $server : ''] = true;
                $minimumLines += $line['minimum_applied'] ? 1 : 0;
            }

            $rows[] = [
                'user' => $user,
                'terms' => FeeTerms::for($user),
                'negotiated' => $user->management_fee_percent !== null || $user->management_fee_minimum_pence !== null || $user->cover_margin_percent !== null,
                'servers' => count($servers),
                'server_cost_pence' => $totals['server_cost_pence'],
                'management_fee_pence' => $totals['management_fee_pence'],
                'minimum_lines' => $minimumLines,
                'cover_pence' => $totals['cover_pence'],
                'subtotal_pence' => $totals['subtotal_pence'],
                'status' => match (true) {
                    $invoices !== null => 'Invoiced',
                    $start->isSameMonth(now()) => 'Projected',
                    default => 'Not invoiced yet',
                },
            ];
        }

        return $rows;
    }
}
