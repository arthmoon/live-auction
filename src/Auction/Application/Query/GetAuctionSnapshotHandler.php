<?php

declare(strict_types=1);

namespace App\Auction\Application\Query;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Repository\AuctionRepository;
use Psr\Clock\ClockInterface;

final readonly class GetAuctionSnapshotHandler
{
    public function __construct(
        private AuctionRepository $auctions,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AuctionNotFound
     */
    public function __invoke(GetAuctionSnapshot $query): AuctionSnapshot
    {
        $auction = $this->auctions->get(AuctionId::fromString($query->auctionId));

        // Read once. Everything below that depends on the time depends on
        // this reading of it.
        $now = $this->clock->now();
        $softClose = $auction->softClose();

        return new AuctionSnapshot(
            $auction->id()->value,
            $auction->lotId()->value,
            $auction->status()->value,
            $auction->startingPrice()->minorAmount(),
            $auction->bidIncrement()->minorAmount(),
            $auction->startingPrice()->currency(),
            $auction->currentPrice()?->minorAmount(),
            $auction->bidCount(),
            $auction->minimumBid()->minorAmount(),
            $auction->startsAt(),
            $auction->endsAt(),
            $auction->isTakingBids($now),
            $auction->isEnding($now),
            $softClose?->windowSeconds,
            $softClose?->extensionSeconds,
            $now,
        );
    }
}
