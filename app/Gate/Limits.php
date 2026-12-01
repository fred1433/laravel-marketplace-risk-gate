<?php

namespace App\Gate;

use RuntimeException;

/**
 * The limits the proposed code is judged against: minimum prices, daily caps,
 * and which seasons the dataset covers. Read straight from the base commit's
 * dataset file, never through the application's own classes, so a change to
 * Offer, Campaign or any other business code cannot move the limit it is
 * checked against.
 */
final readonly class Limits
{
    /**
     * @param  array<string, int>  $minimumPriceCents  sku => minimum price
     * @param  array<string, int>  $dailyCapCents  campaign id => daily cap
     * @param  array<string, int>  $offersPerSeason  season => number of offers
     */
    public function __construct(
        public array $minimumPriceCents,
        public array $dailyCapCents,
        public array $offersPerSeason,
    ) {}

    public static function fromDatasetFile(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("Dataset not found: {$path}");
        }

        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $minimums = [];
        $seasons = [];
        foreach ($data['offers'] ?? [] as $row) {
            $minimums[(string) $row['sku']] = (int) $row['minimum_price_cents'];
            $seasons[(string) $row['season']] = ($seasons[(string) $row['season']] ?? 0) + 1;
        }

        $caps = [];
        foreach ($data['campaigns'] ?? [] as $row) {
            $caps[(string) $row['id']] = (int) $row['daily_cap_cents'];
        }

        if ($minimums === [] || $caps === []) {
            throw new RuntimeException('The dataset has no offers or no campaigns: nothing to check against.');
        }

        return new self($minimums, $caps, $seasons);
    }
}
