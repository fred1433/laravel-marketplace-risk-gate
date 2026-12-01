<?php

namespace RiskGate;

use App\Ads\Campaign;
use App\Pricing\Offer;
use RuntimeException;

final readonly class SampleDataset
{
    /**
     * @param  list<Offer>  $offers
     * @param  list<Campaign>  $campaigns
     * @param  list<array{id:int, sku:string, quantity:int, business_date:string}>  $inboundNeeds
     */
    public function __construct(
        public string $id,
        public string $sha256,
        public string $currency,
        public array $offers,
        public array $campaigns,
        public array $inboundNeeds,
    ) {}

    public static function load(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("Dataset not found: {$path}");
        }

        $raw = file_get_contents($path);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        if (($data['fictional'] ?? false) !== true) {
            throw new RuntimeException('The gate only runs on a dataset marked fictional.');
        }

        $currency = $data['currency'];

        return new self(
            id: $data['id'],
            sha256: hash('sha256', $raw),
            currency: $currency,
            offers: array_map(fn (array $row) => Offer::fromArray($row, $currency), $data['offers']),
            campaigns: array_map(fn (array $row) => Campaign::fromArray($row, $currency), $data['campaigns']),
            inboundNeeds: $data['inbound_needs'],
        );
    }

    public static function defaultPath(): string
    {
        return base_path(config('gate.dataset'));
    }
}
