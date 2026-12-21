<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use DateTimeImmutable;

/**
 * What a bidder is told when a bid is taken: enough to redraw the auction
 * without asking again — the price they set, where it sits in the order, the
 * end as it now stands, and what the next bid has to be.
 */
final readonly class BidReceipt
{
    public function __construct(
        public string $bidId,
        public int $amountMinor,
        public string $currency,
        public int $sequence,
        public DateTimeImmutable $endsAt,
        public int $minimumNextBidMinor,
    ) {}
}
