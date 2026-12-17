<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class DraftLot
{
    public function __construct(
        public string $sellerId,
        public string $categoryId,
        public string $title,
        public string $description,
        /** Minor units: cents, not euros. The rule against float money starts at the edge. */
        public int $startingPriceMinor,
        public string $currency,
        public ?int $reservePriceMinor = null,
    ) {}
}
