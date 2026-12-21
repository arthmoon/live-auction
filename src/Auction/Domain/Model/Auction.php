<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Auction\Domain\Event\AuctionClosed;
use App\Auction\Domain\Event\AuctionExtended;
use App\Auction\Domain\Event\AuctionScheduled;
use App\Auction\Domain\Event\AuctionStarted;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Money\Money;
use DateTimeImmutable;

/**
 * One lot, offered between two instants.
 *
 * This aggregate owns the clock of the sale — when bidding opens, when it
 * closes, how a late bid moves the end — and the terms it is run on. Price
 * and leader belong here too and arrive with bidding: taking a bid, moving
 * the price and moving the end are one decision and cannot be made in two
 * places (ADR 0018).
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
     * Applies soft-close to a bid that has just been accepted.
     *
     * Called from inside the transaction that accepted it, so that a bid and
     * the extension it earned are one fact. A bid that extended an auction in
     * a second transaction could be rolled back after the clock had already
     * moved for everyone watching.
     *
     * @throws AuctionRejected
     */
    public function extendFor(DateTimeImmutable $bidAt): void
    {
        if (AuctionStatus::Live !== $this->status) {
            throw AuctionRejected::notLive($this->status);
        }

        if ($this->hasEndedBy($bidAt)) {
            throw AuctionRejected::alreadyOver();
        }

        $extended = $this->softClose?->appliedTo($this->endsAt, $bidAt);

        if (!$extended instanceof DateTimeImmutable) {
            return;
        }

        $previous = $this->endsAt;
        $this->endsAt = $extended;

        $this->recordThat(new AuctionExtended($this->id->value, $previous, $extended, $bidAt));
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
