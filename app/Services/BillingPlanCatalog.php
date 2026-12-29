<?php

namespace App\Services;

use App\Services\Billing\PlanCatalogue;
use Laravel\Cashier\Cashier;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

class BillingPlanCatalog
{
    public function __construct(private readonly PlanCatalogue $plans) {}

    /**
     * Every recurring charge Lifna puts on a customer's "default" subscription.
     *
     * @return list<array{key: string, name: string, price_pence: int, env: string, stripe_price_id: ?string, creatable: bool, interval: string}>
     */
    public function items(): array
    {
        $items = [
            ['live_plan', 'Live plan (per site)', config('lifna.base_price_pence'), 'LIFNA_LIVE_PLAN_STRIPE_PRICE_ID', config('lifna.live_plan_stripe_price_id'), true],
            ['storage_block', 'Extra storage block', config('lifna.storage.block_price_pence'), 'LIFNA_STORAGE_STRIPE_PRICE_ID', config('lifna.storage.stripe_price_id'), true],
            ['visitor_block', 'Extra visitors block', config('lifna.visitors.block_price_pence'), 'LIFNA_VISITOR_STRIPE_PRICE_ID', config('lifna.visitors.stripe_price_id'), true],
            ['search', 'Search (Meilisearch)', config('lifna.meilisearch.price_pence'), 'LIFNA_MEILISEARCH_STRIPE_PRICE_ID', config('lifna.meilisearch.stripe_price_id'), true],
            ['queues', 'Queues (RabbitMQ)', config('lifna.rabbitmq.price_pence'), 'LIFNA_RABBITMQ_STRIPE_PRICE_ID', config('lifna.rabbitmq.stripe_price_id'), true],
            ['agency_seat', 'Agency team seat', config('lifna.agency_seat_price_pence'), 'LIFNA_AGENCY_SEAT_STRIPE_PRICE_ID', config('lifna.agency_seat_stripe_price_id'), true],
            // Usage-based: Stripe needs a billing meter for this, which is set up in the dashboard.
            ['cdn_overage_gb', 'CDN bandwidth overage (per GB)', config('lifna.bunny.overage_price_pence_per_gb'), 'LIFNA_BUNNY_OVERAGE_STRIPE_PRICE_ID', config('lifna.bunny.overage_stripe_price_id'), false],
        ];

        // A Stripe price can't have its amount edited, so none is made from a figure that may still change.
        foreach ($this->plans->onSale() as $plan) {
            $items[] = ['plan_' . $plan->key, "{$plan->label} plan (per workspace)", $plan->pricePence, 'LIFNA_PLAN_' . strtoupper($plan->key) . '_STRIPE_PRICE_ID', $plan->stripePriceId, $plan->pricePublished];
            if ($plan->yearlyPence !== null) {
                $items[] = ["plan_{$plan->key}_yearly", "{$plan->label} plan, paid yearly (per workspace)", $plan->yearlyPence, 'LIFNA_PLAN_' . strtoupper($plan->key) . '_STRIPE_YEARLY_PRICE_ID', $plan->yearlyStripePriceId, $plan->pricePublished, 'year'];
            }
        }

        // array_values: with this many items PHPStan stops treating the mapped literal as a list.
        return array_values(array_map(fn (array $item): array => [
            'key' => $item[0],
            'name' => $item[1],
            'price_pence' => is_numeric($item[2]) ? (int) $item[2] : 0,
            'env' => $item[3],
            'stripe_price_id' => is_string($item[4]) && $item[4] !== '' ? $item[4] : null,
            'creatable' => $item[5],
            'interval' => $item[6] ?? 'month',
        ], $items));
    }

    /**
     * Finds the GBP price for an item by its lookup key, creating the product and price if Stripe has none.
     *
     * @param  array{key: string, name: string, price_pence: int, interval: string}  $item
     */
    public function findOrCreatePrice(array $item): string
    {
        $stripe = $this->stripe();
        $lookupKey = 'lifna_' . $item['key'] . ($item['interval'] === 'month' ? '_monthly_' : '_') . $item['price_pence'];

        $existing = $stripe->prices->all(['lookup_keys' => [$lookupKey], 'active' => true, 'limit' => 1]);
        if (isset($existing->data[0])) {
            return $existing->data[0]->id;
        }

        // A yearly price never shares the monthly one's product, or the launch price would come off a whole year too.
        $productId = $this->plans->find(str_replace('plan_', '', $item['key']))->stripeProductId
            ?? $stripe->products->create(['name' => 'Lifna ' . $item['name']])->id;

        return $stripe->prices->create([
            'product' => $productId,
            'currency' => 'gbp',
            'unit_amount' => $item['price_pence'],
            'recurring' => ['interval' => $item['interval']],
            'lookup_key' => $lookupKey,
        ])->id;
    }

    /**
     * Why a customer would be charged something other than Lifna shows, or null when Stripe agrees. Only reads.
     *
     * @param  array{key: string, price_pence: int, env: string, stripe_price_id: ?string, creatable: bool, interval: string}  $item
     */
    public function priceProblem(array $item): ?string
    {
        if ($item['stripe_price_id'] === null) {
            return "not linked, {$item['env']} is empty.";
        }

        try {
            $price = $this->stripe()->prices->retrieve($item['stripe_price_id']);
        } catch (InvalidRequestException) {
            return "Stripe doesn't know {$item['stripe_price_id']}. It may belong to the other key mode.";
        }

        $charged = sprintf('%s %.2f a %s', strtoupper((string) $price->currency), (int) $price->unit_amount / 100, $price->recurring->interval ?? 'one-off');
        $shown = sprintf('GBP %.2f a %s', $item['price_pence'] / 100, $item['interval']);

        return match (true) {
            ! $price->active => "{$item['stripe_price_id']} is archived in Stripe.",
            $charged !== $shown => "Stripe charges {$charged}, Lifna shows {$shown}.",
            default => null,
        };
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
