<?php

declare(strict_types=1);

namespace App\Tests\Support\Auction;

use App\Auction\Application\Port\BidSerialization;
use App\Auction\Domain\Model\AuctionId;

/**
 * Serial because there is only ever one caller. Keeps the half of the
 * contract a single process can keep: the auction is saved after the work,
 * and not saved when the work throws.
 */
final readonly class InMemoryBidSerialization implements BidSerialization
{
    public function __construct(private InMemoryAuctionRepository $auctions) {}

    public function serialize(AuctionId $id, callable $work): mixed
    {
        $auction = $this->auctions->get($id);
        $result = $work($auction);
        $this->auctions->save($auction);

        return $result;
    }
}
