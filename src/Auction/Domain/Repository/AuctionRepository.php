<?php

declare(strict_types=1);

namespace App\Auction\Domain\Repository;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;

interface AuctionRepository
{
    public function save(Auction $auction): void;

    /**
     * @throws AuctionNotFound
     */
    public function get(AuctionId $id): Auction;
}
