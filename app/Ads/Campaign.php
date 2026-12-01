<?php

namespace App\Ads;

/**
 * One sponsored-products campaign of the sample catalog. Amounts are integer cents.
 */
final readonly class Campaign
{
    public function __construct(
        public string $id,
        public string $name,
        public string $marketplace,
        public string $currency,
        public int $dailyBudgetCents,
        public int $dailyCapCents,
    ) {}

    public static function fromArray(array $row, string $currency): self
    {
        return new self(
            id: $row['id'],
            name: $row['name'],
            marketplace: $row['marketplace'],
            currency: $currency,
            dailyBudgetCents: (int) $row['daily_budget_cents'],
            dailyCapCents: (int) $row['daily_cap_cents'],
        );
    }
}
