<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ServerInvoice;
use App\Models\User;
use App\Services\Billing\ServerInvoiceSender;
use App\Services\Billing\ServerInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class InvoiceServersCommand extends Command
{
    protected $signature = 'lifna:invoice-servers {--month= : The month to bill, as YYYY-MM (default: last month)} {--draft : Build the invoices without sending them to Stripe}';

    protected $description = 'Invoice each customer for their dedicated servers for a month, in arrears';

    public function handle(ServerInvoiceService $invoices, ServerInvoiceSender $sender): int
    {
        $option = $this->option('month');
        $month = is_string($option) && $option !== ''
            ? CarbonImmutable::createFromFormat('!Y-m', $option)
            : now()->toImmutable()->subMonthNoOverflow();
        if (! $month instanceof CarbonImmutable) {
            $this->error('Give the month as YYYY-MM.');

            return self::INVALID;
        }

        $failed = 0;
        foreach (User::whereIn('id', $invoices->customersBilledIn($month))->get() as $user) {
            foreach ($invoices->payers($user, $month) as $payer) {
                try {
                    $invoice = $invoices->build($user, $month, $payer);
                    if (! $invoice instanceof ServerInvoice) {
                        continue;
                    }
                    $sent = ! $this->option('draft') && $sender->send($invoice);
                    $this->line(sprintf('%s: £%s %s', $user->email, number_format($invoice->total_pence / 100, 2), $sent ? 'sent' : 'draft'));
                } catch (\Throwable $e) {
                    report($e);
                    $this->error("{$user->email}: {$e->getMessage()}");
                    $failed++;
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
