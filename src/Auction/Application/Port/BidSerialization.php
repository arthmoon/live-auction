<?php

declare(strict_types=1);

namespace App\Auction\Application\Port;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;

/**
 * How bids on one auction are made to happen one after another.
 *
 * The plan names five ways — a row lock, an advisory lock, optimistic
 * retries, a Redis lock, a single writer per auction — and a benchmark that
 * compares them. This is the seam they will be swapped behind. The handler
 * says what a bid does; an implementation of this says how two bids are kept
 * from doing it at once.
 *
 * Whatever the implementation, the contract is the same: the work runs with
 * an auction nobody else is changing, everything it writes is written
 * together or not at all, and the auction is saved at the end.
 */
interface BidSerialization
{
    /**
     * @template T
     *
     * @param callable(Auction): T $work
     *
     * @return T
     *
     * @throws AuctionNotFound
     */
    public function serialize(AuctionId $id, callable $work): mixed;
}
