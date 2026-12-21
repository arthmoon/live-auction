<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Application;

use App\Auction\Application\Command\CloseAuction;
use App\Auction\Application\Command\CloseAuctionHandler;
use App\Auction\Application\Command\ScheduleAuction;
use App\Auction\Application\Command\ScheduleAuctionHandler;
use App\Auction\Application\Command\StartAuction;
use App\Auction\Application\Command\StartAuctionHandler;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\AuctionStatus;
use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Auction\InMemoryAuctionRepository;
use App\Tests\Support\Auction\InMemoryLotClearanceRepository;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A lot goes on the calendar, and the two messages that drive it afterwards
 * arrive when they like and as often as they like.
 */
#[CoversClass(ScheduleAuctionHandler::class)]
#[CoversClass(StartAuctionHandler::class)]
#[CoversClass(CloseAuctionHandler::class)]
#[CoversClass(ScheduleAuction::class)]
#[CoversClass(StartAuction::class)]
#[CoversClass(CloseAuction::class)]
final class ScheduleAuctionTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private const string OPENS = '2026-12-18T12:00:00+00:00';

    private const string ENDS = '2026-12-18T13:00:00+00:00';

    private InMemoryAuctionRepository $auctions;

    private InMemoryLotClearanceRepository $clearances;

    private FrozenClock $clock;

    private ScheduleAuctionHandler $schedule;

    private StartAuctionHandler $start;

    private CloseAuctionHandler $close;

    private LotId $lotId;

    private SaleTerms $terms;

    protected function setUp(): void
    {
        $this->auctions = new InMemoryAuctionRepository();
        $this->clearances = new InMemoryLotClearanceRepository();
        $this->clock = new FrozenClock(self::NOW);

        $this->schedule = new ScheduleAuctionHandler($this->auctions, $this->clearances, $this->clock);
        $this->start = new StartAuctionHandler($this->auctions, $this->clock);
        $this->close = new CloseAuctionHandler($this->auctions, $this->clock);

        $this->lotId = LotId::generate();
        $this->terms = Terms::startingAt(50000, 75000);
        $this->clearances->save(LotClearance::granted($this->lotId, $this->terms, new DateTimeImmutable('2026-12-16T09:00:00+00:00')));
    }

    public function testAnApprovedLotGoesOnTheCalendar(): void
    {
        $id = ($this->schedule)($this->aCommand(60, 90));

        $auction = $this->auctions->get($id);
        self::assertSame(AuctionStatus::Scheduled, $auction->status());
        self::assertTrue($auction->lotId()->equals($this->lotId));
        self::assertSame(self::OPENS, $auction->startsAt()->format(DATE_RFC3339));
        self::assertSame(self::ENDS, $auction->endsAt()->format(DATE_RFC3339));
        self::assertSame(self::NOW, $auction->scheduledAt()->format(DATE_RFC3339));
        self::assertSame(1000, $auction->bidIncrement()->minorAmount());

        $rule = $auction->softClose();
        self::assertInstanceOf(SoftCloseRule::class, $rule);
        self::assertSame(60, $rule->windowSeconds);
        self::assertSame(90, $rule->extensionSeconds);
    }

    /**
     * The seller's terms are taken as they were approved; nothing about them
     * is in the request, so nothing about them can be changed by it.
     */
    public function testTheAuctionIsRunOnTheTermsTheLotWasApprovedOn(): void
    {
        $id = ($this->schedule)($this->aCommand(null, null));

        $auction = $this->auctions->get($id);
        self::assertTrue($auction->sellerId()->equals($this->terms->sellerId));
        self::assertTrue($auction->startingPrice()->equals($this->terms->startingPrice));
        self::assertSame(75000, $auction->reservePrice()?->minorAmount());
    }

    /**
     * The request says how many minor units; in which currency is not the
     * request's to say.
     */
    public function testTheIncrementIsInTheCurrencyOfTheSale(): void
    {
        $id = ($this->schedule)($this->aCommand(null, null));

        self::assertSame('EUR', $this->auctions->get($id)->bidIncrement()->currency());
    }

    public function testAnIncrementOfNothingIsRefused(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('bid increment has to be more than nothing');

        ($this->schedule)(new ScheduleAuction(
            $this->lotId->value,
            new DateTimeImmutable(self::OPENS),
            new DateTimeImmutable(self::ENDS),
            0,
        ));
    }

    public function testASaleMayHaveNoSoftCloseAtAll(): void
    {
        $id = ($this->schedule)($this->aCommand(null, null));

        self::assertNull($this->auctions->get($id)->softClose());
    }

    /**
     * Half a rule is not a smaller rule. It is a mistake in the request, and
     * it is refused rather than completed with a guess.
     */
    #[DataProvider('halfRules')]
    public function testHalfASoftCloseRuleIsRefused(?int $window, ?int $extension): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('more than nothing');

        ($this->schedule)($this->aCommand($window, $extension));
    }

    /**
     * @return iterable<string, array{?int, ?int}>
     */
    public static function halfRules(): iterable
    {
        yield 'a window and no extension' => [60, null];
        yield 'an extension and no window' => [null, 90];
    }

    /**
     * This context sells what it has been told it may sell, and silence is
     * not permission.
     */
    public function testALotNobodyHasHeardOfIsRefused(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('approved');

        ($this->schedule)(new ScheduleAuction(
            LotId::generate()->value,
            new DateTimeImmutable(self::OPENS),
            new DateTimeImmutable(self::ENDS),
            1000,
        ));
    }

    public function testAWithdrawnLotIsRefused(): void
    {
        $clearance = $this->clearances->forLot($this->lotId);
        self::assertInstanceOf(LotClearance::class, $clearance);
        $clearance->revoke(new DateTimeImmutable('2026-12-16T10:00:00+00:00'));

        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('approved');

        ($this->schedule)($this->aCommand(null, null));
    }

    /**
     * One thing is sold once at a time; a second auction for it would have
     * two winners.
     */
    public function testALotAlreadyOnTheCalendarIsRefused(): void
    {
        ($this->schedule)($this->aCommand(null, null));

        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('has not finished');

        ($this->schedule)($this->aCommand(null, null));
    }

    public function testALotThatDidNotSellCanBeOfferedAgain(): void
    {
        $first = ($this->schedule)($this->aCommand(null, null));
        $this->clock->moveTo(self::ENDS);
        ($this->close)(new CloseAuction($first->value));

        $second = ($this->schedule)(new ScheduleAuction(
            $this->lotId->value,
            new DateTimeImmutable('2026-12-19T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-19T13:00:00+00:00'),
            1000,
        ));

        self::assertFalse($second->equals($first));
        self::assertCount(2, $this->auctions->all());
    }

    public function testTheScheduleItselfIsStillChecked(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('shorter than 60 seconds');

        ($this->schedule)(new ScheduleAuction(
            $this->lotId->value,
            new DateTimeImmutable(self::OPENS),
            new DateTimeImmutable('2026-12-18T12:00:30+00:00'),
            1000,
        ));
    }

    /**
     * The moment bidding opened is the moment the handler ran, not anything
     * the message carried: a message can sit in a queue.
     */
    public function testBiddingOpensWhenTheMessageArrives(): void
    {
        $id = ($this->schedule)($this->aCommand(null, null));
        $this->clock->moveTo('2026-12-18T12:00:02+00:00');

        ($this->start)(new StartAuction($id->value));

        $auction = $this->auctions->get($id);
        self::assertSame(AuctionStatus::Live, $auction->status());
        self::assertSame('2026-12-18T12:00:02+00:00', $auction->startedAt()?->format(DATE_RFC3339));
    }

    /**
     * Thrown on purpose. The transport retries a little later, which is the
     * right recovery, obtained by not writing one.
     */
    public function testAStartThatArrivesEarlyIsRefusedSoThatItIsRetried(): void
    {
        $id = ($this->schedule)($this->aCommand(null, null));

        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('not due to start yet');

        ($this->start)(new StartAuction($id->value));
    }

    public function testAStartDeliveredTwiceOpensItOnce(): void
    {
        $id = ($this->schedule)($this->aCommand(null, null));
        $this->clock->moveTo(self::OPENS);
        ($this->start)(new StartAuction($id->value));

        $this->clock->advance('5 minutes');
        ($this->start)(new StartAuction($id->value));

        self::assertSame(self::OPENS, $this->auctions->get($id)->startedAt()?->format(DATE_RFC3339));
    }

    public function testBiddingEndsWhenTheMessageArrives(): void
    {
        $id = $this->aLiveAuction();
        $this->clock->moveTo('2026-12-18T13:00:01+00:00');

        ($this->close)(new CloseAuction($id->value));

        $auction = $this->auctions->get($id);
        self::assertSame(AuctionStatus::Closed, $auction->status());
        self::assertSame('2026-12-18T13:00:01+00:00', $auction->closedAt()?->format(DATE_RFC3339));
    }

    /**
     * Most closes that arrive are stale: the end moved after they were sent.
     * The aggregate tells them apart by its own end, which is why the message
     * carries nothing but an id.
     */
    public function testACloseSentBeforeAnExtensionChangesNothing(): void
    {
        $id = $this->aLiveAuction();
        $this->clock->moveTo('2026-12-18T12:59:59+00:00');

        ($this->close)(new CloseAuction($id->value));

        self::assertSame(AuctionStatus::Live, $this->auctions->get($id)->status());
    }

    public function testStartingAnAuctionThatIsNotThere(): void
    {
        $this->expectException(AuctionNotFound::class);

        ($this->start)(new StartAuction(AuctionId::generate()->value));
    }

    public function testClosingAnAuctionThatIsNotThere(): void
    {
        $this->expectException(AuctionNotFound::class);

        ($this->close)(new CloseAuction(AuctionId::generate()->value));
    }

    private function aLiveAuction(): AuctionId
    {
        $id = ($this->schedule)($this->aCommand(null, null));
        $this->clock->moveTo(self::OPENS);
        ($this->start)(new StartAuction($id->value));

        return $id;
    }

    private function aCommand(?int $window, ?int $extension): ScheduleAuction
    {
        return new ScheduleAuction(
            $this->lotId->value,
            new DateTimeImmutable(self::OPENS),
            new DateTimeImmutable(self::ENDS),
            1000,
            $window,
            $extension,
        );
    }
}
