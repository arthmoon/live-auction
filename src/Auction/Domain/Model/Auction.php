<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Auction\Domain\Event\AuctionClosed;
use App\Auction\Domain\Event\AuctionExtended;
use App\Auction\Domain\Event\AuctionScheduled;
use App\Auction\Domain\Event\AuctionStarted;
use App\Auction\Domain\Event\BidAccepted;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Exception\BidRejected;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Money\Money;
use DateTimeImmutable;

/**
 * One lot, offered between two instants.
 *
 * This aggregate owns the clock of the sale — when bidding opens, when it
 * closes, how a late bid moves the end — the terms it is run on, and the
 * bidding itself: price, leader, and the next acceptable bid. Taking a bid,
 * moving the price and moving the end are one decision and are not made in
 * two places (ADR 0018).
 *
 * Two of its three transitions arrive as time-triggered messages, delivered
 * at least once. So "already done" is not an error here, and neither is
 * "no longer due": both are what a correct mechanism looks like from inside.
 */
final class Auction extends AggregateRoot
{
    private function __construct(
        private readonly AuctionId $id,
        private readonly LotId $lotId,
        private readonly SellerId $sellerId,
        private readonly int $startingPriceMinor,
        private readonly ?int $reservePriceMinor,
        private readonly int $bidIncrementMinor,
        private readonly string $currency,
        private readonly DateTimeImmutable $startsAt,
        private DateTimeImmutable $endsAt,
        private readonly ?SoftCloseRule $softClose,
        private AuctionStatus $status,
        private ?int $currentPriceMinor,
        private ?BidderId $leaderId,
        private int $bidCount,
        private readonly DateTimeImmutable $scheduledAt,
        private ?DateTimeImmutable $startedAt,
        private ?DateTimeImmutable $closedAt,
    ) {}

    /**
     * @throws AuctionRejected
     */
    public static function schedule(
        AuctionId $id,
        LotId $lotId,
        SaleTerms $terms,
        Money $bidIncrement,
        Schedule $schedule,
        ?SoftCloseRule $softClose,
        DateTimeImmutable $at,
    ): self {
        // The terms come from the seller and the curator and are taken as
        // they are. The increment is the house's own, set here, and has to
        // make sense next to them.
        if (!$bidIncrement->isPositive()) {
            throw AuctionRejected::incrementNotPositive();
        }

        if ($bidIncrement->currency() !== $terms->startingPrice->currency()) {
            throw AuctionRejected::incrementInAnotherCurrency();
        }

        // An auction that begins before it is announced is an auction nobody
        // could have come to.
        if ($at >= $schedule->startsAt) {
            throw AuctionRejected::startsInThePast();
        }

        $auction = new self(
            $id,
            $lotId,
            $terms->sellerId,
            $terms->startingPrice->minorAmount(),
            $terms->reservePrice?->minorAmount(),
            $bidIncrement->minorAmount(),
            $terms->startingPrice->currency(),
            $schedule->startsAt,
            $schedule->endsAt,
            $softClose,
            AuctionStatus::Scheduled,
            null,
            null,
            0,
            $at,
            null,
            null,
        );

        $auction->recordThat(new AuctionScheduled(
            $id->value,
            $lotId->value,
            $terms->startingPrice->minorAmount(),
            $bidIncrement->minorAmount(),
            $terms->startingPrice->currency(),
            $schedule->startsAt,
            $schedule->endsAt,
            $at,
        ));

        return $auction;
    }

    /**
     * Opens bidding. A repeat does nothing: the message that says "start" is
     * delivered at least once, and the second copy must not re-announce an
     * auction that has been running for an hour.
     *
     * Arriving early is different. That is not a replay, it is a schedule
     * nobody honoured, and silence would hide it.
     *
     * @throws AuctionRejected
     */
    public function start(DateTimeImmutable $at): void
    {
        if (AuctionStatus::Scheduled !== $this->status) {
            return;
        }

        if (!$this->hasStartedBy($at)) {
            throw AuctionRejected::notYetDueToStart();
        }

        $this->status = AuctionStatus::Live;
        $this->startedAt = $at;

        $this->recordThat(new AuctionStarted(
            $this->id->value,
            $this->lotId->value,
            $this->endsAt,
            $at,
        ));
    }

    /**
     * Ends bidding, if it is actually due.
     *
     * Every extension schedules a fresh close message and leaves the old one
     * in flight. The old one arrives at an end that has moved, and the guard
     * below is what makes it harmless — which is the entire reason a close
     * can be scheduled at a time that is still allowed to change.
     *
     * An auction that was never started can still be closed. The worker that
     * should have opened it may simply have been down, and in that case the
     * sale is over and nothing happened in it. Refusing here would leave a
     * row that can never leave "scheduled".
     */
    public function close(DateTimeImmutable $at): void
    {
        if (AuctionStatus::Closed === $this->status) {
            return;
        }

        if (!$this->hasEndedBy($at)) {
            return;
        }

        $this->status = AuctionStatus::Closed;
        $this->closedAt = $at;

        $this->recordThat(new AuctionClosed($this->id->value, $this->lotId->value, $at));
    }

    /**
     * Takes a bid, or says why not.
     *
     * Everything a bid changes is changed here, in one call and so in one
     * transaction: the price, the leader, and — through soft-close — the end.
     * That is why bidding lives in this aggregate at all (ADR 0018). A bid
     * accepted in one place and an end moved in another could be split by a
     * crash or a rollback, and a bid in the last second that was taken but
     * did not extend the auction is a lot sold to the wrong person.
     *
     * The moment is the caller's to give and should be the time the bid is
     * actually being decided — after any lock around it is held — not when it
     * arrived. Bids are ordered by when they are decided, and a bid that
     * waited for the lock past the end has waited too long.
     *
     * @throws BidRejected
     */
    public function placeBid(BidId $bidId, BidderId $bidder, Money $amount, DateTimeImmutable $at): Bid
    {
        if (!$this->isTakingBids($at)) {
            throw BidRejected::notTakingBids();
        }

        if ($bidder->isSeller($this->sellerId)) {
            throw BidRejected::sellerCannotBid();
        }

        // Before any comparison: the money library refuses to compare across
        // currencies, and would say so in its own words rather than ours.
        if ($amount->currency() !== $this->currency) {
            throw BidRejected::inAnotherCurrency($this->currency);
        }

        if ($this->leaderId instanceof BidderId && $this->leaderId->equals($bidder)) {
            throw BidRejected::alreadyLeading();
        }

        $minimum = $this->minimumBid();

        if ($amount->isLessThan($minimum)) {
            throw BidRejected::belowMinimum($minimum);
        }

        $this->currentPriceMinor = $amount->minorAmount();
        $this->leaderId = $bidder;
        ++$this->bidCount;

        $bid = Bid::accepted($bidId, $this->id, $bidder, $amount, $this->bidCount, $at);

        // Worked out before either event is recorded, so that the bid is
        // announced with the end as it stands after the bid, and is
        // announced first: the extension is its consequence.
        $previousEnd = $this->endsAt;
        $extended = $this->softClose?->appliedTo($this->endsAt, $at);

        if ($extended instanceof DateTimeImmutable) {
            $this->endsAt = $extended;
        }

        $this->recordThat(new BidAccepted(
            $this->id->value,
            $bidId->value,
            $bidder->value,
            $amount->minorAmount(),
            $this->currency,
            $this->bidCount,
            $this->endsAt,
            $at,
        ));

        if ($extended instanceof DateTimeImmutable) {
            $this->recordThat(new AuctionExtended($this->id->value, $previousEnd, $extended, $at));
        }

        return $bid;
    }

    /**
     * The lowest amount the next bid may be: the starting price until
     * somebody bids, one increment above the current price after.
     *
     * Public, because a bidder needs to see it before bidding — a form that
     * makes people guess the minimum is a form that collects refusals.
     */
    public function minimumBid(): Money
    {
        return null === $this->currentPriceMinor
            ? $this->startingPrice()
            : Money::ofMinor($this->currentPriceMinor + $this->bidIncrementMinor, $this->currency);
    }

    /**
     * Null until somebody bids. Not the starting price: an auction nobody
     * has bid on has no price, it has an asking price.
     */
    public function currentPrice(): ?Money
    {
        return null === $this->currentPriceMinor
            ? null
            : Money::ofMinor($this->currentPriceMinor, $this->currency);
    }

    public function leaderId(): ?BidderId
    {
        return $this->leaderId;
    }

    public function bidCount(): int
    {
        return $this->bidCount;
    }

    /**
     * The "ending" of the plan and of the alerting, answered rather than
     * stored. True only while a bid would still move the end.
     */
    public function isEnding(DateTimeImmutable $at): bool
    {
        return AuctionStatus::Live === $this->status
            && $this->softClose instanceof SoftCloseRule
            && $at >= $this->softClose->windowOpensAt($this->endsAt)
            && !$this->hasEndedBy($at);
    }

    public function isTakingBids(DateTimeImmutable $at): bool
    {
        return AuctionStatus::Live === $this->status && !$this->hasEndedBy($at);
    }

    public function id(): AuctionId
    {
        return $this->id;
    }

    public function lotId(): LotId
    {
        return $this->lotId;
    }

    public function status(): AuctionStatus
    {
        return $this->status;
    }

    public function sellerId(): SellerId
    {
        return $this->sellerId;
    }

    /**
     * Prices are stored as minor units and a currency, for the reason given
     * on Catalog's Lot: a price in one opaque column cannot be asked about in
     * SQL. The vocabulary is still Money.
     */
    public function startingPrice(): Money
    {
        return Money::ofMinor($this->startingPriceMinor, $this->currency);
    }

    /**
     * The price below which the lot does not sell. Known to the house and
     * the seller and to nobody bidding: it is never part of anything this
     * aggregate announces.
     */
    public function reservePrice(): ?Money
    {
        return null === $this->reservePriceMinor
            ? null
            : Money::ofMinor($this->reservePriceMinor, $this->currency);
    }

    public function bidIncrement(): Money
    {
        return Money::ofMinor($this->bidIncrementMinor, $this->currency);
    }

    public function startsAt(): DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function endsAt(): DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function softClose(): ?SoftCloseRule
    {
        return $this->softClose;
    }

    private function hasStartedBy(DateTimeImmutable $at): bool
    {
        return $at >= $this->startsAt;
    }

    private function hasEndedBy(DateTimeImmutable $at): bool
    {
        return $at >= $this->endsAt;
    }

    public function scheduledAt(): DateTimeImmutable
    {
        return $this->scheduledAt;
    }

    public function startedAt(): ?DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function closedAt(): ?DateTimeImmutable
    {
        return $this->closedAt;
    }
}
