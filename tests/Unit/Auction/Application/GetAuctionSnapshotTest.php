<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Application;

use App\Auction\Application\Query\AuctionSnapshot;
use App\Auction\Application\Query\GetAuctionSnapshot;
use App\Auction\Application\Query\GetAuctionSnapshotHandler;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Shared\Domain\Clock\FrozenClock;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\InMemoryAuctionRepository;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An auction as it stands at one instant, and the instant.
 */
#[CoversClass(GetAuctionSnapshotHandler::class)]
#[CoversClass(GetAuctionSnapshot::class)]
#[CoversClass(AuctionSnapshot::class)]
final class GetAuctionSnapshotTest extends TestCase
{
    private const string OPENS = '2026-12-18T12:00:00+00:00';

    private const string ENDS = '2026-12-18T13:00:00+00:00';

    private InMemoryAuctionRepository $auctions;

    private FrozenClock $clock;

    private GetAuctionSnapshotHandler $handler;

    protected function setUp(): void
    {
        $this->auctions = new InMemoryAuctionRepository();
        $this->clock = new FrozenClock('2026-12-17T09:00:00+00:00');
        $this->handler = new GetAuctionSnapshotHandler($this->auctions, $this->clock);
    }

    public function testAScheduledAuctionIsNotYetTakingBids(): void
    {
        $auction = $this->anAuction(SoftCloseRule::of(60, 90));

        $snapshot = ($this->handler)(new GetAuctionSnapshot($auction->id()->value));

        self::assertSame($auction->id()->value, $snapshot->id);
        self::assertSame($auction->lotId()->value, $snapshot->lotId);
        self::assertSame('scheduled', $snapshot->status);
        self::assertSame(50000, $snapshot->startingPriceMinor);
        self::assertSame(1000, $snapshot->bidIncrementMinor);
        self::assertSame('EUR', $snapshot->currency);
        self::assertNull($snapshot->currentPriceMinor);
        self::assertSame(0, $snapshot->bidCount);
        self::assertSame(50000, $snapshot->minimumBidMinor);
        self::assertSame(self::OPENS, $snapshot->startsAt->format(DATE_RFC3339));
        self::assertSame(self::ENDS, $snapshot->endsAt->format(DATE_RFC3339));
        self::assertFalse($snapshot->takingBids);
        self::assertFalse($snapshot->ending);
        self::assertSame(60, $snapshot->softCloseWindowSeconds);
        self::assertSame(90, $snapshot->softCloseExtensionSeconds);
        self::assertSame('2026-12-17T09:00:00+00:00', $snapshot->serverTime->format(DATE_RFC3339));
    }

    /**
     * The booleans and serverTime come from one reading of the clock, so the
     * snapshot cannot say "taking bids" about one instant and give the time
     * of another.
     */
    public function testALiveAuctionInItsLastMinuteIsBothTakingBidsAndEnding(): void
    {
        $auction = $this->anAuction(SoftCloseRule::of(60, 90));
        $auction->start(new DateTimeImmutable(self::OPENS));
        $this->clock->moveTo('2026-12-18T12:59:30+00:00');

        $snapshot = ($this->handler)(new GetAuctionSnapshot($auction->id()->value));

        self::assertSame('live', $snapshot->status);
        self::assertTrue($snapshot->takingBids);
        self::assertTrue($snapshot->ending);
        self::assertSame('2026-12-18T12:59:30+00:00', $snapshot->serverTime->format(DATE_RFC3339));
    }

    /**
     * Live in the row, over on the clock: the close message has not arrived
     * yet. A client is told the truth about bids, not the status column.
     */
    public function testAnAuctionPastItsEndButNotYetClosedIsNotTakingBids(): void
    {
        $auction = $this->anAuction(null);
        $auction->start(new DateTimeImmutable(self::OPENS));
        $this->clock->moveTo(self::ENDS);

        $snapshot = ($this->handler)(new GetAuctionSnapshot($auction->id()->value));

        self::assertSame('live', $snapshot->status);
        self::assertFalse($snapshot->takingBids);
        self::assertFalse($snapshot->ending);
        self::assertNull($snapshot->softCloseWindowSeconds);
        self::assertNull($snapshot->softCloseExtensionSeconds);
    }

    public function testAnAuctionThatHasBeenBidOnShowsWhereItStands(): void
    {
        $auction = $this->anAuction(null);
        $auction->start(new DateTimeImmutable(self::OPENS));
        $auction->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(52500, 'EUR'), new DateTimeImmutable('2026-12-18T12:10:00+00:00'));
        $this->clock->moveTo('2026-12-18T12:20:00+00:00');

        $snapshot = ($this->handler)(new GetAuctionSnapshot($auction->id()->value));

        self::assertSame(52500, $snapshot->currentPriceMinor);
        self::assertSame(1, $snapshot->bidCount);
        self::assertSame(53500, $snapshot->minimumBidMinor);
    }

    public function testAskingAboutAnAuctionThatIsNotThere(): void
    {
        $this->expectException(AuctionNotFound::class);

        ($this->handler)(new GetAuctionSnapshot(AuctionId::generate()->value));
    }

    private function anAuction(?SoftCloseRule $rule): Auction
    {
        $auction = Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            $rule,
            new DateTimeImmutable('2026-12-17T08:00:00+00:00'),
        );
        $this->auctions->save($auction);

        return $auction;
    }
}
