<?php

namespace App\Inbound;

final readonly class PlanRequest
{
    public function __construct(
        public string $clientToken,
        public string $sku,
        public int $quantity,
    ) {}
}
