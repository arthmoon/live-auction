<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Auction\Domain\Exception\AuctionRejected;
use DateTimeImmutable;

/**
 * When an auction is to run: two instants and the rules about the gap.
 *
 * It is what a caller hands in, not what the aggregate keeps. Inside, the two
 * instants are plain columns — the sweeper asks the database for auctions
 * whose end has passed, and a question like that has to be answerable in SQL.
 * The end also moves, and a validated pair whose end can change is a pair
 * whose validation stopped meaning anything.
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
}
