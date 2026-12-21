<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use DateTimeImmutable;

final readonly class ScheduleAuction
{
    /**
     * Soft-close is both numbers or neither. One without the other is not a
     * smaller rule, it is a mistake in the request, and it is refused rather
     * than completed with a guess.
     */
    public function __construct(
        public string $lotId,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        /** Minor units, in the currency the lot is sold in. The house's own number: the seller sets where bidding starts, not how fast it climbs. */
        public int $bidIncrementMinor,
        public ?int $softCloseWindowSeconds = null,
        public ?int $softCloseExtensionSeconds = null,
    ) {}
}
