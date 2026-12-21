<?php

declare(strict_types=1);

namespace App\Shared\Contract\Auction;

/**
 * The names Auction publishes under. See CatalogEvents for why they are
 * defined once and read from both sides.
 */
final class AuctionEvents
{
    /**
     * Payload: auctionId, lotId, startingPriceMinor, bidIncrementMinor,
     * currency, startsAt, endsAt.
     */
    public const string SCHEDULED = 'auction.scheduled';

    /** Payload: auctionId, previousEndsAt, endsAt. */
    public const string EXTENDED = 'auction.extended';

    /**
     * Payload: auctionId, bidId, bidderId, amountMinor, currency, sequence,
     * endsAt. bidderId is an account id: internal only.
     */
    public const string BID_ACCEPTED = 'auction.bid_accepted';
}
