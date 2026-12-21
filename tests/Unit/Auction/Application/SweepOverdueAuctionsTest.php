<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Application;

use App\Auction\Application\Command\CloseAuction;
use App\Auction\Application\Command\StartAuction;
use App\Auction\Application\Command\SweepOverdueAuctions;
use App\Auction\Application\Command\SweepOverdueAuctionsHandler;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Auction\InMemoryAuctionRepository;
use App\Tests\Support\Auction\Terms;
use App\Tests\Support\Catalog\CollectingBus;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The safety net: what should have happened a while ago and has not is asked
 * for again, with the same command the lost alarm would have carried.
 */
#[CoversClass(SweepOverdueAuctionsHandler::class)]
#[CoversClass(SweepOverdueAuctions::class)]
final class SweepOverdueAuctionsTest extends TestCase
{
    private const string OPENS = '2026-12-18T12:00:00+00:00';

    private const string ENDS = '2026-12-18T13:00:00+00:00';

    private InMemoryAuctionRepository $auctions;

    private CollectingBus $bus;

    private FrozenClock $clock;

    private SweepOverdueAuctionsHandler $sweep;

    protected function setUp(): void
    {
        $this->auctions = new InMemoryAuctionRepository();
        $this->bus = new CollectingBus();
        $this->clock = new FrozenClock(self::OPENS);
        $this->sweep = new SweepOverdueAuctionsHandler($this->auctions, $this->bus, $this->clock);
    }

    public function testAnAuctionThatShouldHaveOpenedAWhileAgoIsAskedToOpen(): void
    {
        $auction = $this->aScheduledAuction();
        $this->clock->moveTo('2026-12-18T12:00:11+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertCount(1, $this->bus->dispatched);
        self::assertInstanceOf(StartAuction::class, $this->bus->dispatched[0]);
        self::assertSame($auction->id()->value, $this->bus->dispatched[0]->auctionId);
    }

    /**
     * In ordinary running the alarm is a couple of seconds late by design,
     * and the net must not get there first.
     */
    public function testAnAuctionOnlyJustDueIsLeftToItsAlarm(): void
    {
        $this->aScheduledAuction();
        $this->clock->moveTo('2026-12-18T12:00:09+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertSame([], $this->bus->dispatched);
    }

    public function testTheGraceEndsExactlyWhereItSaysItDoes(): void
    {
        $this->aScheduledAuction();
        $this->clock->moveTo('2026-12-18T12:00:10+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertCount(1, $this->bus->dispatched);
    }

    public function testAnAuctionThatShouldHaveClosedAWhileAgoIsAskedToClose(): void
    {
        $auction = $this->aLiveAuction();
        $this->clock->moveTo('2026-12-18T13:00:11+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertCount(1, $this->bus->dispatched);
        self::assertInstanceOf(CloseAuction::class, $this->bus->dispatched[0]);
        self::assertSame($auction->id()->value, $this->bus->dispatched[0]->auctionId);
    }

    public function testALiveAuctionStillInsideItsTimeIsLeftAlone(): void
    {
        $this->aLiveAuction();
        $this->clock->moveTo('2026-12-18T12:59:59+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertSame([], $this->bus->dispatched);
    }

    /**
     * Opened before it is closed, so that it records having run — however
     * briefly — rather than going from scheduled straight to closed.
     */
    public function testAnAuctionThatMissedBothAlarmsIsOpenedAndThenClosed(): void
    {
        $auction = $this->aScheduledAuction();
        $this->clock->moveTo('2026-12-18T14:00:00+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertCount(2, $this->bus->dispatched);
        self::assertInstanceOf(StartAuction::class, $this->bus->dispatched[0]);
        self::assertInstanceOf(CloseAuction::class, $this->bus->dispatched[1]);
        self::assertSame($auction->id()->value, $this->bus->dispatched[1]->auctionId);
    }

    public function testAClosedAuctionIsNobodysProblem(): void
    {
        $auction = $this->aLiveAuction();
        $auction->close(new DateTimeImmutable(self::ENDS));
        $this->clock->moveTo('2026-12-19T00:00:00+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertSame([], $this->bus->dispatched);
    }

    /**
     * A backlog is worked off in slices. One pass that tried to take all of
     * it would be one pass that never finished.
     */
    public function testOnePassTakesNoMoreThanItsBatch(): void
    {
        for ($i = 0; $i <= SweepOverdueAuctionsHandler::BATCH; ++$i) {
            $this->aScheduledAuction();
        }
        $this->clock->moveTo('2026-12-18T12:30:00+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertCount(SweepOverdueAuctionsHandler::BATCH, $this->bus->dispatched);
    }

    /**
     * Sent now, not scheduled: the moment these were due has already gone.
     */
    public function testNothingIsDeferred(): void
    {
        $this->aScheduledAuction();
        $this->clock->moveTo('2026-12-18T12:30:00+00:00');

        ($this->sweep)(new SweepOverdueAuctions());

        self::assertSame([], $this->bus->scheduled);
    }

    private function aScheduledAuction(): Auction
    {
        $auction = Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            null,
            new DateTimeImmutable('2026-12-17T09:00:00+00:00'),
        );
        $this->auctions->save($auction);

        return $auction;
    }

    private function aLiveAuction(): Auction
    {
        $auction = $this->aScheduledAuction();
        $auction->start(new DateTimeImmutable(self::OPENS));

        return $auction;
    }
}
