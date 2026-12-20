<?php

declare(strict_types=1);

namespace App\Auction\Domain\Repository;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;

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
}
