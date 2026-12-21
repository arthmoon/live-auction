<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Application;

use App\Auction\Application\Command\BidReceipt;
use App\Auction\Application\Command\PlaceBid;
use App\Auction\Application\Command\PlaceBidHandler;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\BidRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Shared\Domain\Clock\FrozenClock;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\InMemoryAuctionRepository;
use App\Tests\Support\Auction\InMemoryBidRepository;
use App\Tests\Support\Auction\InMemoryBidSerialization;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The handler joins what a bid does to how bids are kept apart, and adds one
 * decision of its own: the moment a bid is judged at.
 */
#[CoversClass(PlaceBidHandler::class)]
#[CoversClass(PlaceBid::class)]
#[CoversClass(BidReceipt::class)]
final class PlaceBidTest extends TestCase
{
    private const string OPENS = '2026-12-18T12:00:00+00:00';

    private const string ENDS = '2026-12-18T13:00:00+00:00';

    private InMemoryAuctionRepository $auctions;

    private InMemoryBidRepository $bids;

    private FrozenClock $clock;

    private PlaceBidHandler $handler;

    private Auction $auction;

    protected function setUp(): void
    {
        $this->auctions = new InMemoryAuctionRepository();
        $this->bids = new InMemoryBidRepository();
        $this->clock = new FrozenClock('2026-12-18T12:30:00+00:00');
        $this->handler = new PlaceBidHandler(new InMemoryBidSerialization($this->auctions), $this->bids, $this->clock);

        $this->auction = Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::startingAt(50000),
            Money::ofMinor(1000, 'EUR'),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            SoftCloseRule::of(60, 90),
            new DateTimeImmutable('2026-12-17T09:00:00+00:00'),
        );
        $this->auction->start(new DateTimeImmutable(self::OPENS));
        $this->auctions->save($this->auction);
    }

    /**
     * Enough to redraw the auction without asking again.
     */
    public function testATakenBidComesBackAsAReceipt(): void
    {
        $receipt = ($this->handler)(new PlaceBid($this->auction->id()->value, BidderId::generate()->value, 52500));

        self::assertSame(52500, $receipt->amountMinor);
        self::assertSame('EUR', $receipt->currency);
        self::assertSame(1, $receipt->sequence);
        self::assertSame(self::ENDS, $receipt->endsAt->format(DATE_RFC3339));
        self::assertSame(53500, $receipt->minimumNextBidMinor);
    }

    public function testTheBidIsHandedOverToBeWrittenDown(): void
    {
        $bidder = BidderId::generate();

        $receipt = ($this->handler)(new PlaceBid($this->auction->id()->value, $bidder->value, 50000));

        $bids = $this->bids->forAuction($this->auction->id());
        self::assertCount(1, $bids);
        self::assertSame($receipt->bidId, $bids[0]->id()->value);
        self::assertTrue($bids[0]->bidderId()->equals($bidder));
        self::assertSame(50000, $bids[0]->amount()->minorAmount());
    }

    /**
     * Read inside the serialised work, not when the request arrived.
     */
    public function testABidIsJudgedAtTheMomentItIsDecided(): void
    {
        $this->clock->moveTo('2026-12-18T12:59:30+00:00');

        $receipt = ($this->handler)(new PlaceBid($this->auction->id()->value, BidderId::generate()->value, 50000));

        $bids = $this->bids->forAuction($this->auction->id());
        self::assertCount(1, $bids);
        self::assertSame('2026-12-18T12:59:30+00:00', $bids[0]->placedAt()->format(DATE_RFC3339));
        self::assertSame('2026-12-18T13:01:00+00:00', $receipt->endsAt->format(DATE_RFC3339), 'The receipt carries the end the bid earned.');
    }

    public function testTheAmountIsTakenInTheCurrencyOfTheAuction(): void
    {
        ($this->handler)(new PlaceBid($this->auction->id()->value, BidderId::generate()->value, 50000));

        $bids = $this->bids->forAuction($this->auction->id());
        self::assertCount(1, $bids);
        self::assertSame('EUR', $bids[0]->amount()->currency());
    }

    public function testARefusedBidIsNotWrittenDown(): void
    {
        try {
            ($this->handler)(new PlaceBid($this->auction->id()->value, BidderId::generate()->value, 49999));
            self::fail('A bid below the starting price was taken.');
        } catch (BidRejected) {
        }

        self::assertSame([], $this->bids->forAuction($this->auction->id()));
        self::assertSame(0, $this->auctions->get($this->auction->id())->bidCount());
    }

    public function testABidOnAnAuctionThatIsNotThere(): void
    {
        $this->expectException(AuctionNotFound::class);

        ($this->handler)(new PlaceBid(AuctionId::generate()->value, BidderId::generate()->value, 50000));
    }
}
