<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use Illuminate\Support\Carbon;

/** One invoice as the payment provider has it. */
final readonly class WorkspaceInvoice
{
    public function __construct(
        public string $number,
        public Carbon $date,
        public int $totalPence,
        public string $currency,
        public string $status,
        public ?string $url,
        public string $description = '',
    ) {}
}
