<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Shared\Domain\Money\Money;
use DateTimeImmutable;

/**
 * One accepted bid, written down for good.
 *
 * Only Auction makes these: a bid exists because an auction took it, never
 * the other way round. It is kept apart from the aggregate because an auction
 * with three hundred bids should not have to load three hundred bids to take
 * the next one — the aggregate holds what the next decision needs, and this
 * is the record of every decision so far.
 *
 * Append-only. Nothing here changes after it is made, and the table has no
 * reason ever to see an UPDATE: a retracted bid, when there is such a thing,
 * is a new record, not an edited one.
 *
 * The sequence is the bid's place in its auction, starting at one, and the
 * table holds it unique per auction. Serialising bids is the job of the lock
 * around them; this is the check that the lock did its job, and it fails
 * loudly the day it did not.
 */
final readonly class Bid
{
    private function __construct(
        private BidId $id,
        private AuctionId $auctionId,
        private BidderId $bidderId,
        private int $amountMinor,
        private string $currency,
        private int $sequence,
        private DateTimeImmutable $placedAt,
    ) {}

    /**
     * @internal Called by Auction::placeBid() and nothing else.
     */
    public static function accepted(
        BidId $id,
        AuctionId $auctionId,
        BidderId $bidderId,
        Money $amount,
        int $sequence,
        DateTimeImmutable $placedAt,
    ): self {
        return new self(
            $id,
            $auctionId,
            $bidderId,
            $amount->minorAmount(),
            $amount->currency(),
            $sequence,
            $placedAt,
        );
    }

    public function id(): BidId
    {
        return $this->id;
    }

    public function auctionId(): AuctionId
    {
        return $this->auctionId;
    }

    public function bidderId(): BidderId
    {
        return $this->bidderId;
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amountMinor, $this->currency);
    }

    public function sequence(): int
    {
        return $this->sequence;
    }

    public function placedAt(): DateTimeImmutable
    {
        return $this->placedAt;
    }
}
