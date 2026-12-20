<?php

declare(strict_types=1);

namespace App\Auction\Domain\Repository;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;
use DateTimeImmutable;

interface AuctionRepository
{
    public function save(Auction $auction): void;

    /**
     * @throws AuctionNotFound
     */
    public function get(AuctionId $id): Auction;

    /**
     * Whether the lot is already scheduled or on sale. One thing is sold
     * once at a time; a second auction for it would have two winners.
     */
    public function hasUnfinishedFor(LotId $lotId): bool;

    /**
     * Still scheduled, though due to open at or before the given moment.
     * Oldest first, so that a backlog is worked off in the order it formed.
     *
     * @param positive-int $limit
     *
     * @return list<Auction>
     */
    public function overdueToStart(DateTimeImmutable $since, int $limit): array;

    /**
     * Not yet closed, though due to end at or before the given moment —
     * whether it ever opened or not.
     *
     * @param positive-int $limit
     *
     * @return list<Auction>
     */
    public function overdueToClose(DateTimeImmutable $since, int $limit): array;
}
