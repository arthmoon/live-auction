<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Domain;

use App\Auction\Domain\Event\AuctionExtended;
use App\Auction\Domain\Event\BidAccepted;
use App\Auction\Domain\Exception\BidRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\Bid;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SellerId;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Shared\Domain\Money\Money;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What a bid is allowed to be, and everything one bid changes at once.
 *
 * The sale here starts at 500.00 EUR with a 10.00 increment.
 */
#[CoversClass(Auction::class)]
#[CoversClass(Bid::class)]
#[CoversClass(BidderId::class)]
#[CoversClass(BidRejected::class)]
#[CoversClass(BidAccepted::class)]
final class BiddingTest extends TestCase
{
    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    private const string DURING = '2026-12-18T12:30:00.000+00:00';

    private SellerId $seller;

    protected function setUp(): void
    {
        $this->seller = SellerId::generate();
    }

    public function testNobodyHasBidSoThereIsNoPriceOnlyAStartingPoint(): void
    {
        $auction = $this->live();

        self::assertNull($auction->currentPrice());
        self::assertNull($auction->leaderId());
        self::assertSame(0, $auction->bidCount());
        self::assertTrue($auction->minimumBid()->equals($this->eur(50000)), 'The first bid may be exactly the starting price.');
    }

    public function testAFirstBidAtTheStartingPriceIsTaken(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();
        $bidder = BidderId::generate();
        $bidId = BidId::generate();

        $bid = $auction->placeBid($bidId, $bidder, $this->eur(50000), $this->at(self::DURING));

        self::assertTrue($bid->id()->equals($bidId));
        self::assertTrue($bid->auctionId()->equals($auction->id()));
        self::assertTrue($bid->bidderId()->equals($bidder));
        self::assertTrue($bid->amount()->equals($this->eur(50000)));
        self::assertSame(1, $bid->sequence());
        self::assertSame(self::DURING, $bid->placedAt()->format(DATE_RFC3339_EXTENDED));

        self::assertTrue($auction->currentPrice()?->equals($this->eur(50000)) ?? false);
        self::assertTrue($auction->leaderId()?->equals($bidder) ?? false);
        self::assertSame(1, $auction->bidCount());
        self::assertTrue($auction->minimumBid()->equals($this->eur(51000)), 'One increment above the price now.');
    }

    public function testATakenBidIsAnnouncedWithEverythingAWatcherNeeds(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();
        $bidder = BidderId::generate();
        $bidId = BidId::generate();

        $auction->placeBid($bidId, $bidder, $this->eur(52500), $this->at(self::DURING));

        $events = $auction->releaseEvents();
        self::assertCount(1, $events, 'Outside the soft-close window: a bid and nothing else.');
        $event = $events[0];
        self::assertInstanceOf(BidAccepted::class, $event);
        self::assertSame('auction.bid_accepted', $event::eventName());
        self::assertSame($auction->id()->value, $event->aggregateId());
        self::assertSame(self::DURING, $event->occurredAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(
            [
                'auctionId' => $auction->id()->value,
                'bidId' => $bidId->value,
                'bidderId' => $bidder->value,
                'amountMinor' => 52500,
                'currency' => 'EUR',
                'sequence' => 1,
                'endsAt' => self::ENDS,
            ],
            $event->payload(),
        );
    }

    public function testABidMayBeAboveTheMinimumByAnyAmount(): void
    {
        $auction = $this->live();

        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(77777), $this->at(self::DURING));

        self::assertTrue($auction->minimumBid()->equals($this->eur(78777)));
    }

    public function testEachBidHasToBeatTheLastByAtLeastTheIncrement(): void
    {
        $auction = $this->live();
        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at(self::DURING));

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('The lowest bid this auction will take now is EUR 510.00.');

        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50999), $this->at(self::DURING));
    }

    public function testExactlyOneIncrementMoreIsEnough(): void
    {
        $auction = $this->live();
        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at(self::DURING));

        $bid = $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(51000), $this->at(self::DURING));

        self::assertSame(2, $bid->sequence());
        self::assertSame(2, $auction->bidCount());
    }

    public function testAFirstBidBelowTheStartingPriceIsRefused(): void
    {
        $auction = $this->live();

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('EUR 500.00');

        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(49999), $this->at(self::DURING));
    }

    /**
     * A refused bid changes nothing — not the price, not the count, and it
     * announces nothing.
     */
    public function testARefusedBidLeavesNoTrace(): void
    {
        $auction = $this->live();
        $leader = BidderId::generate();
        $auction->placeBid(BidId::generate(), $leader, $this->eur(50000), $this->at(self::DURING));
        $auction->releaseEvents();

        try {
            $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50001), $this->at(self::DURING));
            self::fail('A bid below the minimum was taken.');
        } catch (BidRejected) {
        }

        self::assertTrue($auction->currentPrice()?->equals($this->eur(50000)) ?? false);
        self::assertTrue($auction->leaderId()?->equals($leader) ?? false);
        self::assertSame(1, $auction->bidCount());
        self::assertSame([], $auction->releaseEvents());
    }

    /**
     * Shill bidding: the oldest way of cheating at an auction.
     */
    public function testTheSellerCannotBidOnTheirOwnLot(): void
    {
        $auction = $this->live();

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('A seller cannot bid on their own lot.');

        $auction->placeBid(BidId::generate(), BidderId::fromString($this->seller->value), $this->eur(50000), $this->at(self::DURING));
    }

    public function testASellerMayBidOnSomebodyElsesLot(): void
    {
        $auction = $this->live();

        $bid = $auction->placeBid(BidId::generate(), BidderId::fromString(SellerId::generate()->value), $this->eur(50000), $this->at(self::DURING));

        self::assertSame(1, $bid->sequence());
    }

    /**
     * Without proxy bidding, raising your own winning bid only raises what
     * you will pay, against nobody. Almost always a double click.
     */
    public function testTheLeaderCannotOutbidThemselves(): void
    {
        $auction = $this->live();
        $leader = BidderId::generate();
        $auction->placeBid(BidId::generate(), $leader, $this->eur(50000), $this->at(self::DURING));

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('already the highest bidder');

        $auction->placeBid(BidId::generate(), $leader, $this->eur(60000), $this->at(self::DURING));
    }

    public function testSomebodyOutbidMayBidAgain(): void
    {
        $auction = $this->live();
        $first = BidderId::generate();
        $auction->placeBid(BidId::generate(), $first, $this->eur(50000), $this->at(self::DURING));
        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(51000), $this->at(self::DURING));

        $auction->placeBid(BidId::generate(), $first, $this->eur(52000), $this->at(self::DURING));

        self::assertTrue($auction->leaderId()?->equals($first) ?? false);
        self::assertSame(3, $auction->bidCount());
    }

    /**
     * Refused in our words, before the money library gets to refuse the
     * comparison in its own.
     */
    public function testABidInAnotherCurrencyIsRefused(): void
    {
        $auction = $this->live();

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('Bids on this auction are made in EUR.');

        $auction->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(90000, 'USD'), $this->at(self::DURING));
    }

    public function testNoBidsBeforeTheAuctionOpens(): void
    {
        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('not taking bids');

        $this->scheduled()->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at(self::DURING));
    }

    /**
     * The close message may not have arrived yet; the clock has. A bid is
     * judged against the end, not against the status column.
     */
    public function testNoBidsOnceTheTimeIsUpEvenIfNobodyHasClosedIt(): void
    {
        $auction = $this->live();

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('not taking bids');

        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at(self::ENDS));
    }

    public function testTheLastInstantBeforeTheEndStillCounts(): void
    {
        $auction = $this->live();

        $bid = $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at('2026-12-18T12:59:59.999+00:00'));

        self::assertSame(1, $bid->sequence());
    }

    public function testNoBidsOnAClosedAuction(): void
    {
        $auction = $this->live();
        $auction->close($this->at(self::ENDS));

        $this->expectException(BidRejected::class);
        $this->expectExceptionMessage('not taking bids');

        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at('2026-12-18T12:59:00.000+00:00'));
    }

    /**
     * One call, one transaction, everything a bid changes. The bid is
     * announced first, with the end as it stands after it; the extension
     * follows as its consequence.
     */
    public function testALateBidIsAnnouncedWithTheEndItEarned(): void
    {
        $auction = $this->live(SoftCloseRule::of(60, 90));
        $auction->releaseEvents();

        $auction->placeBid(BidId::generate(), BidderId::generate(), $this->eur(50000), $this->at('2026-12-18T12:59:30.000+00:00'));

        $events = $auction->releaseEvents();
        self::assertCount(2, $events);
        self::assertInstanceOf(BidAccepted::class, $events[0]);
        self::assertSame('2026-12-18T13:01:00.000+00:00', $events[0]->payload()['endsAt']);
        self::assertInstanceOf(AuctionExtended::class, $events[1]);
        self::assertSame('2026-12-18T13:01:00.000+00:00', $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * Who is selling is told apart from who is bidding by the account,
     * though the two names are different types.
     */
    public function testABidderKnowsWhetherTheyAreTheSeller(): void
    {
        $seller = SellerId::generate();

        self::assertTrue(BidderId::fromString($seller->value)->isSeller($seller));
        self::assertFalse(BidderId::generate()->isSeller($seller));
    }

    private function live(?SoftCloseRule $rule = null): Auction
    {
        $auction = $this->scheduled($rule);
        $auction->start($this->at(self::OPENS));

        return $auction;
    }

    private function scheduled(?SoftCloseRule $rule = null): Auction
    {
        return Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            SaleTerms::of($this->seller, $this->eur(50000), null),
            $this->eur(1000),
            Schedule::from($this->at(self::OPENS), $this->at(self::ENDS)),
            $rule,
            $this->at('2026-12-17T09:00:00.000+00:00'),
        );
    }

    private function eur(int $minor): Money
    {
        return Money::ofMinor($minor, 'EUR');
    }

    private function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }
}
