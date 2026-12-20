<?php

declare(strict_types=1);

namespace App\Tests\Support\Auction;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\AuctionStatus;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Repository\AuctionRepository;

final class InMemoryAuctionRepository implements AuctionRepository
{
    /** @var array<string, Auction> */
    private array $auctions = [];

    public function save(Auction $auction): void
    {
        $this->auctions[$auction->id()->value] = $auction;
    }

    public function get(AuctionId $id): Auction
    {
        return $this->auctions[$id->value] ?? throw AuctionNotFound::withId($id);
    }

    public function hasUnfinishedFor(LotId $lotId): bool
    {
        return array_any(
            $this->auctions,
            static fn(Auction $auction): bool => $auction->lotId()->equals($lotId)
                && AuctionStatus::Closed !== $auction->status(),
        );
    }

    /**
     * @return list<Auction>
     */
    public function all(): array
    {
        return array_values($this->auctions);
    }
}
