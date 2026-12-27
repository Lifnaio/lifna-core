<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

/** Who a workspace's invoices are made out to, and what they are charged to. Kept by the payment provider, not by Lifna. */
final readonly class BillingDetails
{
    public function __construct(
        public string $name,
        public string $email,
        public string $line1 = '',
        public string $line2 = '',
        public string $city = '',
        public string $state = '',
        public string $postalCode = '',
        public string $country = '',
        public string $taxNumber = '',
        public ?string $paymentType = null,
        public ?string $cardLastFour = null,
        public ?string $cardExpires = null,
    ) {}

    /** @return array<string, string> */
    public function invoiceFields(): array
    {
        return [
            'name' => $this->name, 'email' => $this->email, 'line1' => $this->line1, 'line2' => $this->line2, 'city' => $this->city,
            'state' => $this->state, 'postalCode' => $this->postalCode, 'country' => $this->country, 'taxNumber' => $this->taxNumber,
        ];
    }
}
