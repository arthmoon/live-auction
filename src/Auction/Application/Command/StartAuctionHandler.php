<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Repository\AuctionRepository;
use Psr\Clock\ClockInterface;

/**
 * Arrives from the queue at the appointed time, at least once.
 *
 * The time used is the clock's now, not anything carried in the message. A
 * message can sit in a queue; the moment bidding actually opened is the
 * moment this ran.
 *
 * If it somehow arrives early the aggregate refuses, the exception leaves,
 * and the transport retries a little later — which is the right recovery,
 * obtained by not writing one.
 */
final readonly class StartAuctionHandler
{
    public function __construct(
        private AuctionRepository $auctions,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AuctionNotFound
     * @throws AuctionRejected
     */
    public function __invoke(StartAuction $command): void
    {
        $auction = $this->auctions->get(AuctionId::fromString($command->auctionId));

        $auction->start($this->clock->now());

        $this->auctions->save($auction);
    }
}
