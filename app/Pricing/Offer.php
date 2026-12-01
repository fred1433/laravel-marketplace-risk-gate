<?php

namespace App\Pricing;

/**
 * One marketplace offer of the sample catalog. Amounts are integer cents.
 */
final readonly class Offer
{
    public function __construct(
        public string $sku,
        public string $style,
        public string $color,
        public string $size,
        public string $marketplace,
        public string $season,
        public string $currency,
        public int $listPriceCents,
        public int $minimumPriceCents,
    ) {}

    public static function fromArray(array $row, string $currency): self
    {
        return new self(
            sku: $row['sku'],
            style: $row['style'],
            color: $row['color'],
            size: $row['size'],
            marketplace: $row['marketplace'],
            season: $row['season'],
            currency: $currency,
            listPriceCents: (int) $row['list_price_cents'],
            minimumPriceCents: (int) $row['minimum_price_cents'],
        );
    }
}
