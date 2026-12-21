<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Auction\Domain\Repository\LotClearanceRepository;
use App\Shared\Domain\Money\Money;
use Psr\Clock\ClockInterface;

/**
 * Puts a lot on the calendar.
 *
 * What it conspicuously does not do is arrange for the auction to open and
 * close. A handler that saved the auction and then queued those two messages
 * could die between the save and the queue, leaving a sale that is scheduled
 * and will never start. The auction's own event does that job instead: it is
 * written in the same transaction as the auction and is delivered for
 * certain, and the subscriber that hears it sets the clock.
 */
final readonly class ScheduleAuctionHandler
{
    public function __construct(
        private AuctionRepository $auctions,
        private LotClearanceRepository $clearances,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AuctionRejected
     */
    public function __invoke(ScheduleAuction $command): AuctionId
    {
        $lotId = LotId::fromString($command->lotId);

        // Nothing heard about a lot is the same answer as "withdrawn": this
        // context sells what it has been told it may sell, and silence is
        // not permission.
        $terms = $this->clearances->forLot($lotId)?->saleTerms();

        if (!$terms instanceof SaleTerms) {
            throw AuctionRejected::lotNotCleared();
        }

        if ($this->auctions->hasUnfinishedFor($lotId)) {
            throw AuctionRejected::lotAlreadyOnSale();
        }

        $auction = Auction::schedule(
            AuctionId::generate(),
            $lotId,
            $terms,
            Money::ofMinor($command->bidIncrementMinor, $terms->startingPrice->currency()),
            Schedule::from($command->startsAt, $command->endsAt),
            $this->softClose($command),
            $this->clock->now(),
        );

        $this->auctions->save($auction);

        return $auction->id();
    }

    /**
     * @throws AuctionRejected
     */
    private function softClose(ScheduleAuction $command): ?SoftCloseRule
    {
        if (null === $command->softCloseWindowSeconds && null === $command->softCloseExtensionSeconds) {
            return null;
        }

        // Half a rule falls through to here with a zero in the missing half,
        // and is refused by the rule itself for exactly the reason it should
        // be: a window or an extension of nothing.
        return SoftCloseRule::of(
            $command->softCloseWindowSeconds ?? 0,
            $command->softCloseExtensionSeconds ?? 0,
        );
    }
}
