<?php

declare(strict_types=1);

namespace App\Auction\Domain\Repository;

use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\Bid;

interface BidRepository
{
    /**
     * Hands the bid over to be written, and does not write it.
     *
     * Unlike every other repository here, this one does not flush. A bid is
     * written by the same flush that writes the auction that accepted it, in
     * one transaction: a bid saved on its own could land without the price it
     * set, or the price without the bid that set it.
     */
    public function add(Bid $bid): void;

    /**
     * In the order they were accepted.
     *
     * @return list<Bid>
     */
    public function forAuction(AuctionId $auctionId): array;
}
