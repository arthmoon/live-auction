<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Auction\Domain\Exception\AuctionRejected;
use DateInterval;
use DateTimeImmutable;

/**
 * When an auction runs. Two instants and the rules about the gap between them.
 *
 * The end moves: soft-close pushes it, and that is the whole reason this is a
 * value object the aggregate replaces rather than two fields it edits.
 */
final readonly class Schedule
{
    /** Below a minute there is no time to see the lot, let alone bid on it. */
    public const int MINIMUM_SECONDS = 60;

    /** A month. Past that it is a listing, not an auction. */
    public const int MAXIMUM_SECONDS = 30 * 24 * 60 * 60;

    private function __construct(
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
    ) {}

    /**
     * @throws AuctionRejected
     */
    public static function from(DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): self
    {
        $seconds = $endsAt->getTimestamp() - $startsAt->getTimestamp();

        if ($seconds < self::MINIMUM_SECONDS) {
            throw AuctionRejected::tooShort(self::MINIMUM_SECONDS);
        }

        if ($seconds > self::MAXIMUM_SECONDS) {
            throw AuctionRejected::tooLong(self::MAXIMUM_SECONDS);
        }

        return new self($startsAt, $endsAt);
    }

    /**
     * The same auction, running a little longer.
     *
     * No maximum is enforced here on purpose. MAXIMUM_SECONDS limits what a
     * curator may schedule; a chain of last-second bids is bidders deciding
     * how long they want to go on, and cutting them off at an arbitrary
     * ceiling would hand the lot to whoever bid when the clock ran out of
     * permission rather than to whoever bid highest.
     */
    public function endingAt(DateTimeImmutable $endsAt): self
    {
        return new self($this->startsAt, $endsAt);
    }

    public function hasStartedBy(DateTimeImmutable $at): bool
    {
        return $at >= $this->startsAt;
    }

    public function hasEndedBy(DateTimeImmutable $at): bool
    {
        return $at >= $this->endsAt;
    }

    public function isWithinLast(int $seconds, DateTimeImmutable $at): bool
    {
        return !$this->hasEndedBy($at)
            && $at >= $this->endsAt->sub(new DateInterval(\sprintf('PT%dS', $seconds)));
    }
}
