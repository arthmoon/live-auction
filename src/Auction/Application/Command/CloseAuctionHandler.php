<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Repository\AuctionRepository;
use Psr\Clock\ClockInterface;

/**
 * Arrives when an auction was due to end — at some point, as it was then.
 *
 * Every extension queues a fresh one of these and leaves the old one in
 * flight, so most of the copies that arrive are stale: the end has moved
 * since they were sent. The aggregate tells them apart by looking at its own
 * end, not at anything in the message, which is why the message carries
 * nothing but an id. A stale close changes nothing and is saved as nothing.
 */
final readonly class CloseAuctionHandler
{
    public function __construct(
        private AuctionRepository $auctions,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AuctionNotFound
     */
    public function __invoke(CloseAuction $command): void
    {
        $auction = $this->auctions->get(AuctionId::fromString($command->auctionId));

        $auction->close($this->clock->now());

        $this->auctions->save($auction);
    }
}
