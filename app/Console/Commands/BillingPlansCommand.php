<?php

namespace App\Console\Commands;

use App\Services\BillingPlanCatalog;
use Illuminate\Console\Command;

class BillingPlansCommand extends Command
{
    protected $signature = 'lifna:billing-plans {--create : Create missing prices in Stripe and print the env lines to set}
        {--plans : Only the workspace plans}
        {--check : Compare each linked price with Stripe, without changing anything}';

    protected $description = 'Show which billing plans and add-ons are linked to Stripe prices';

    public function handle(BillingPlanCatalog $catalog): int
    {
        $items = $catalog->items();
        if ($this->option('plans')) {
            $items = array_values(array_filter($items, fn (array $item): bool => str_starts_with((string) $item['key'], 'plan_')));
        }

        $this->table(['Plan', 'Price', 'Env var', 'Stripe price'], array_map(fn (array $item): array => [
            $item['name'],
            '£' . number_format($item['price_pence'] / 100, 2) . " a {$item['interval']}" . (str_starts_with($item['key'], 'plan_') && ! $item['creatable'] ? ' (not confirmed)' : ''),
            $item['env'],
            $item['stripe_price_id'] ?? 'not linked',
        ], $items));

        if ($this->option('check')) {
            return $this->check($catalog, $items);
        }

        if (! $this->option('create')) {
            return self::SUCCESS;
        }

        $envLines = [];
        foreach ($items as $item) {
            if ($item['stripe_price_id'] !== null) {
                continue;
            }

            if (! $item['creatable'] && str_starts_with($item['key'], 'plan_')) {
                $this->warn("{$item['name']} has no confirmed price: set its amount and LIFNA_PLAN_PRICES_CONFIRMED=true first.");

                continue;
            }

            if (! $item['creatable']) {
                $this->warn("{$item['name']} is usage-based: create its metered price in the Stripe dashboard, then set {$item['env']}.");

                continue;
            }

            $envLines[] = $item['env'] . '=' . $catalog->findOrCreatePrice($item);
        }

        if ($envLines === []) {
            $this->info('Nothing to create.');

            return self::SUCCESS;
        }

        $this->info('Set these in the environment, then clear the config cache:');
        foreach ($envLines as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    /** @param  list<array{key: string, name: string, price_pence: int, env: string, stripe_price_id: ?string, creatable: bool, interval: string}>  $items */
    private function check(BillingPlanCatalog $catalog, array $items): int
    {
        $wrong = 0;
        foreach ($items as $item) {
            $problem = $catalog->priceProblem($item);
            if ($problem !== null) {
                $wrong++;
                $this->error("{$item['name']}: {$problem}");
            }
        }

        if ($wrong === 0) {
            $this->info('Stripe charges what Lifna shows, for every price listed.');
        }

        return $wrong === 0 ? self::SUCCESS : self::FAILURE;
    }
}
