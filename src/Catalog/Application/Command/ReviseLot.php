<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class ReviseLot
{
    public function __construct(
        public string $lotId,
        public string $sellerId,
        public string $categoryId,
        public string $title,
        public string $description,
        public int $startingPriceMinor,
        public string $currency,
        public ?int $reservePriceMinor = null,
    ) {}
}
