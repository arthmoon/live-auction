<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

final readonly class PlaceBid
{
    /**
     * The amount in minor units of the auction's currency. Which currency is
     * not the request's to say; the auction already knows.
     */
    public function __construct(
        public string $auctionId,
        public string $bidderId,
        public int $amountMinor,
    ) {}
}
