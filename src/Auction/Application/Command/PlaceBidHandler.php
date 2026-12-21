<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use App\Auction\Application\Port\BidSerialization;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\BidRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Repository\BidRepository;
use App\Shared\Domain\Money\Money;
use Psr\Clock\ClockInterface;

/**
 * Takes a bid. What a bid does is the aggregate's; how bids are kept apart
 * is the serialisation strategy's; this only joins the two.
 *
 * The clock is read inside the serialised work, after the auction is held,
 * and not when the request arrived. Bids are ordered by when they are
 * decided, and a bid that waited for the lock past the end has waited too
 * long — however close it was when it left the bidder's hands.
 */
final readonly class PlaceBidHandler
{
    public function __construct(
        private BidSerialization $serialization,
        private BidRepository $bids,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AuctionNotFound
     * @throws BidRejected
     */
    public function __invoke(PlaceBid $command): BidReceipt
    {
        $auctionId = AuctionId::fromString($command->auctionId);
        $bidder = BidderId::fromString($command->bidderId);

        return $this->serialization->serialize($auctionId, function (Auction $auction) use ($bidder, $command): BidReceipt {
            $currency = $auction->startingPrice()->currency();

            $bid = $auction->placeBid(
                BidId::generate(),
                $bidder,
                Money::ofMinor($command->amountMinor, $currency),
                $this->clock->now(),
            );

            $this->bids->add($bid);

            return new BidReceipt(
                $bid->id()->value,
                $bid->amount()->minorAmount(),
                $currency,
                $bid->sequence(),
                $auction->endsAt(),
                $auction->minimumBid()->minorAmount(),
            );
        });
    }
}
