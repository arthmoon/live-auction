<?php

declare(strict_types=1);

namespace App\Tests\Support\Auction;

use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\Bid;
use App\Auction\Domain\Repository\BidRepository;

final class InMemoryBidRepository implements BidRepository
{
    /** @var list<Bid> */
    private array $bids = [];

    public function add(Bid $bid): void
    {
        $this->bids[] = $bid;
    }

    public function forAuction(AuctionId $auctionId): array
    {
        $bids = array_values(array_filter(
            $this->bids,
            static fn(Bid $bid): bool => $bid->auctionId()->equals($auctionId),
        ));
        usort($bids, static fn(Bid $a, Bid $b): int => $a->sequence() <=> $b->sequence());

        return $bids;
    }
}
