<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;

/**
 * The workspace plans, read from config('lifna.plans') and nowhere else. The public pages, the calculator, checkout,
 * server allowances, admin, the plans feed and Stripe setup all ask here, so a change is made once.
 */
class PlanCatalogue
{
    public function pricesConfirmed(): bool
    {
        return config()->boolean('lifna.plans.prices_confirmed', false);
    }

    /** Whether workspaces subscribe and server allowances apply on this install. */
    public function billingEnabled(): bool
    {
        return config()->boolean('lifna.plans.billing_enabled', false);
    }

    /** @return list<Plan> every plan, smallest first, including ones no longer sold */
    public function all(): array
    {
        $plans = [];
        foreach ((array) config('lifna.plans.tiers', []) as $key => $tier) {
            if (is_array($tier)) {
                $plans[] = $this->plan((string) $key, $tier);
            }
        }
        usort($plans, fn (Plan $a, Plan $b): int => $a->servers <=> $b->servers);

        return $plans;
    }

    /** @return list<Plan> the plans on sale */
    public function onSale(): array
    {
        return array_values(array_filter($this->all(), fn (Plan $plan): bool => $plan->available));
    }

    public function find(?string $key): ?Plan
    {
        foreach ($this->all() as $plan) {
            if ($plan->key === $key) {
                return $plan;
            }
        }

        return null;
    }

    public function findByStripePrice(string $priceId): ?Plan
    {
        foreach ($this->all() as $plan) {
            if ($plan->usesStripePrice($priceId)) {
                return $plan;
            }
        }

        return null;
    }

    /** The cheapest plan on sale that covers this many servers, or null when even the largest is too small. */
    public function recommendedFor(int $servers): ?Plan
    {
        $enough = array_filter($this->onSale(), fn (Plan $plan): bool => $plan->servers >= max(1, $servers));
        usort($enough, fn (Plan $a, Plan $b): int => [$a->pricePence, $a->servers] <=> [$b->pricePence, $b->servers]);

        return $enough[0] ?? null;
    }

    public function largest(): ?Plan
    {
        $plans = $this->onSale();

        return $plans === [] ? null : $plans[count($plans) - 1];
    }

    /** The lowest price on offer, such as "£10", or null while no price may be shown. */
    public function startingPrice(): ?string
    {
        $priced = array_filter($this->onSale(), fn (Plan $plan): bool => $plan->pricePublished);
        usort($priced, fn (Plan $a, Plan $b): int => $a->pricePence <=> $b->pricePence);

        return ($priced[0] ?? null)?->price();
    }

    public function trialDays(): int
    {
        return max(0, config()->integer('lifna.plans.trial.days', 0));
    }

    /** How many monthly payments a new customer makes at the launch price. */
    public function launchMonths(): int
    {
        return max(0, config()->integer('lifna.plans.launch.months', 0));
    }

    public function trialNeedsCard(): bool
    {
        return config()->boolean('lifna.plans.trial.card_required', false);
    }

    public function graceDays(): int
    {
        return max(0, config()->integer('lifna.plans.grace_days', 14));
    }

    /** vat_rate, stripe_tax or none; null until it is decided, which keeps checkout closed. */
    public function taxMode(): ?string
    {
        $mode = config('lifna.plans.tax_mode');

        return in_array($mode, ['vat_rate', 'stripe_tax', 'none'], true) ? $mode : null;
    }

    /** Only a VAT-registered business may charge it, so nothing adds or mentions VAT until a mode that does is set. */
    public function chargesVat(): bool
    {
        return in_array($this->taxMode(), ['vat_rate', 'stripe_tax'], true);
    }

    /** Whether checkout would accept this plan. Pages ask here too, so they never offer what it refuses. */
    public function canBeBought(Plan $plan, BillingInterval $interval = BillingInterval::Month): bool
    {
        return $this->billingEnabled() && $this->taxMode() !== null && $plan->purchasable($interval);
    }

    public function checkoutOpen(): bool
    {
        return array_filter($this->onSale(), fn (Plan $plan): bool => $this->canBeBought($plan)) !== [];
    }

    public function soldYearly(): bool
    {
        return array_filter($this->onSale(), fn (Plan $plan): bool => $plan->soldYearly()) !== [];
    }

    /** What paying yearly saves, such as "2 months free", or null when it saves nothing. */
    public function yearlySaving(): ?string
    {
        $plans = array_filter($this->onSale(), fn (Plan $plan): bool => $plan->soldYearly() && $plan->yearlySavingPence() > 0);
        if ($plans === []) {
            return null;
        }
        $months = array_unique(array_map(fn (Plan $plan): float => round($plan->yearlySavingPence() / $plan->pricePence, 4), $plans));
        if (count($months) === 1 && reset($months) === floor(reset($months))) {
            return (int) reset($months) . ' ' . str('month')->plural((int) reset($months)) . ' free';
        }

        return 'save up to ' . Money::short(max(array_map(fn (Plan $plan): int => $plan->yearlySavingPence(), $plans)));
    }

    /** What a price on a page has to say about VAT, or null when there is none. */
    public function taxNote(): ?string
    {
        return $this->chargesVat() ? 'Prices exclude VAT.' : null;
    }

    /**
     * What other sites and the calculator may read: public plan facts, and prices only once they are published.
     *
     * @return array{currency: string, prices_published: bool, tax_note: string|null, trial_days: int, launch_months: int, plans: list<array{key: string, label: string, description: string, servers: int, price_pence: int|null, launch_price_pence: int|null, yearly_price_pence: int|null}>}
     */
    public function publicFeed(): array
    {
        $published = $this->pricesConfirmed();

        return [
            'currency' => $this->currency(),
            'prices_published' => $published,
            'tax_note' => $published ? $this->taxNote() : null,
            'trial_days' => $published && $this->billingEnabled() ? $this->trialDays() : 0,
            'launch_months' => $published ? $this->launchMonths() : 0,
            'plans' => array_map(fn (Plan $plan): array => [
                'key' => $plan->key,
                'label' => $plan->label,
                'description' => $plan->description,
                'servers' => $plan->servers,
                'price_pence' => $plan->pricePublished ? $plan->pricePence : null,
                'launch_price_pence' => $plan->pricePublished ? $plan->launchPence : null,
                'yearly_price_pence' => $plan->soldYearly() ? $plan->yearlyPence : null,
            ], $this->onSale()),
        ];
    }

    private function currency(): string
    {
        return config()->string('lifna.plans.currency', 'GBP');
    }

    /** @param  array<array-key, mixed>  $tier */
    private function plan(string $key, array $tier): Plan
    {
        $pence = is_numeric($tier['price_pence'] ?? null) ? (int) $tier['price_pence'] : 0;
        $launch = is_numeric($tier['launch_price_pence'] ?? null) ? (int) $tier['launch_price_pence'] : 0;
        $yearly = is_numeric($tier['yearly_price_pence'] ?? null) ? (int) $tier['yearly_price_pence'] : 0;
        $text = fn (string $field): ?string => is_string($tier[$field] ?? null) && $tier[$field] !== '' ? $tier[$field] : null;

        return new Plan(
            key: $key,
            label: $text('label') ?? ucfirst($key),
            description: $text('description') ?? '',
            currency: $this->currency(),
            pricePence: $pence,
            servers: is_numeric($tier['servers'] ?? null) ? (int) $tier['servers'] : 0,
            available: (bool) ($tier['available'] ?? true),
            // A plan with no amount set must not go out as free.
            pricePublished: $this->pricesConfirmed() && $pence > 0,
            stripeProductId: $text('stripe_product_id'),
            stripePriceId: $text('stripe_price_id'),
            previousStripePriceIds: array_values(array_filter(array_map(trim(...), explode(',', $text('previous_stripe_price_ids') ?? '')))),
            launchPence: $this->launchMonths() > 0 && $launch > 0 && $launch < $pence ? $launch : null,
            yearlyPence: $yearly > 0 ? $yearly : null,
            yearlyStripePriceId: $text('stripe_yearly_price_id'),
        );
    }
}
