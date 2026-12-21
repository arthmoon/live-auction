<?php

declare(strict_types=1);

namespace App\Auction\Application\Query;

use DateTimeImmutable;

/**
 * An auction as it stands at one instant, and the instant.
 *
 * serverTime is not a courtesy. The countdown is drawn by the client and
 * judged by the server, and the two clocks disagree — a phone can be minutes
 * out. A client that has endsAt alone counts down to its own idea of that
 * moment; one that also has serverTime can measure how wrong its clock is and
 * count down to ours. Without it, "00:05 left" on the screen and "too late"
 * from the server is a bug report waiting to be written.
 *
 * Both moments come from the same reading of the clock as the booleans next
 * to them, so the snapshot cannot say "taking bids" about one instant and
 * give the time of another.
 *
 * Who is leading is not here. The leader is an account, and this is read by
 * anyone; a bidder learns that they lead from the answer to their own bid.
 */
final readonly class AuctionSnapshot
{
    public function __construct(
        public string $id,
        public string $lotId,
        public string $status,
        public int $startingPriceMinor,
        public int $bidIncrementMinor,
        public string $currency,
        public ?int $currentPriceMinor,
        public int $bidCount,
        public int $minimumBidMinor,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public bool $takingBids,
        public bool $ending,
        public ?int $softCloseWindowSeconds,
        public ?int $softCloseExtensionSeconds,
        public DateTimeImmutable $serverTime,
    ) {}
}
