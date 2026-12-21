<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Domain;

use App\Auction\Domain\Event\AuctionClosed;
use App\Auction\Domain\Event\AuctionScheduled;
use App\Auction\Domain\Event\AuctionStarted;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\AuctionStatus;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The clock of a sale: when it opens, when it ends, and what the messages
 * that drive both are allowed to do when they arrive twice.
 */
#[CoversClass(Auction::class)]
#[CoversClass(AuctionStatus::class)]
#[CoversClass(AuctionRejected::class)]
#[CoversClass(AuctionNotFound::class)]
#[CoversClass(AuctionScheduled::class)]
#[CoversClass(AuctionStarted::class)]
#[CoversClass(AuctionClosed::class)]
final class AuctionLifecycleTest extends TestCase
{
    private const string ANNOUNCED = '2026-12-17T09:00:00.000+00:00';

    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    public function testAScheduledAuctionAnnouncesItselfAndNothingElse(): void
    {
        $id = AuctionId::generate();
        $lotId = LotId::generate();

        $terms = Terms::startingAt(50000, 75000);

        $auction = Auction::schedule(
            $id,
            $lotId,
            $terms,
            Money::ofMinor(1000, 'EUR'),
            $this->schedule(),
            SoftCloseRule::of(60, 60),
            $this->at(self::ANNOUNCED),
        );

        self::assertSame(AuctionStatus::Scheduled, $auction->status());
        self::assertTrue($auction->id()->equals($id));
        self::assertTrue($auction->lotId()->equals($lotId));
        self::assertTrue($auction->sellerId()->equals($terms->sellerId));
        self::assertTrue($auction->startingPrice()->equals(Money::ofMinor(50000, 'EUR')));
        self::assertTrue($auction->reservePrice()?->equals(Money::ofMinor(75000, 'EUR')) ?? false);
        self::assertTrue($auction->bidIncrement()->equals(Money::ofMinor(1000, 'EUR')));
        self::assertSame(self::OPENS, $auction->startsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(self::ENDS, $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(self::ANNOUNCED, $auction->scheduledAt()->format(DATE_RFC3339_EXTENDED));
        self::assertNull($auction->startedAt());
        self::assertNull($auction->closedAt());
        self::assertSame(60, $auction->softClose()?->windowSeconds);
        self::assertFalse($auction->isTakingBids($this->at(self::OPENS)));

        $events = $auction->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertInstanceOf(AuctionScheduled::class, $event);
        self::assertSame('auction.scheduled', $event::eventName());
        self::assertSame(1, $event::schemaVersion());
        self::assertSame($id->value, $event->aggregateId());
        self::assertSame(self::ANNOUNCED, $event->occurredAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(
            [
                'auctionId' => $id->value,
                'lotId' => $lotId->value,
                'startingPriceMinor' => 50000,
                'bidIncrementMinor' => 1000,
                'currency' => 'EUR',
                'startsAt' => self::OPENS,
                'endsAt' => self::ENDS,
            ],
            $event->payload(),
            'Where bidding starts and how fast it climbs — and not the reserve: a reserve that is announced is not a reserve.',
        );
    }

    public function testALotWithoutAReserveIsAnAuctionWithoutOne(): void
    {
        self::assertNull($this->scheduled()->reservePrice());
    }

    /**
     * Or bidding never has to go anywhere: every bid could repeat the last.
     */
    public function testAnIncrementOfNothingIsRefused(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('more than nothing');

        $this->scheduledWithIncrement(Money::ofMinor(0, 'EUR'));
    }

    public function testTheSmallestIncrementIsOneMinorUnit(): void
    {
        $auction = $this->scheduledWithIncrement(Money::ofMinor(1, 'EUR'));

        self::assertSame(1, $auction->bidIncrement()->minorAmount());
    }

    public function testAnIncrementInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('currency the lot is sold in');

        $this->scheduledWithIncrement(Money::ofMinor(1000, 'USD'));
    }

    /**
     * An auction that begins before it is announced is an auction nobody
     * could have come to.
     */
    public function testAnAuctionCannotBeScheduledToHaveAlreadyBegun(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('already begun');

        Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            $this->schedule(),
            null,
            $this->at('2026-12-18T12:00:01.000+00:00'),
        );
    }

    public function testAnnouncingItAtTheVerySecondItOpensIsAlreadyTooLate(): void
    {
        $this->expectException(AuctionRejected::class);

        Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            $this->schedule(),
            null,
            $this->at(self::OPENS),
        );
    }

    public function testBiddingOpensAtTheAppointedSecond(): void
    {
        $auction = $this->scheduled();
        $auction->releaseEvents();

        $auction->start($this->at(self::OPENS));

        self::assertSame(AuctionStatus::Live, $auction->status());
        self::assertSame(self::OPENS, $auction->startedAt()?->format(DATE_RFC3339_EXTENDED));
        self::assertTrue($auction->isTakingBids($this->at(self::OPENS)));

        $events = $auction->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertInstanceOf(AuctionStarted::class, $event);
        self::assertSame('auction.started', $event::eventName());
        self::assertSame($auction->id()->value, $event->aggregateId());
        self::assertSame(self::OPENS, $event->occurredAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(
            [
                'auctionId' => $auction->id()->value,
                'lotId' => $auction->lotId()->value,
                'endsAt' => self::ENDS,
            ],
            $event->payload(),
        );
    }

    /**
     * Not a replay but a schedule nobody honoured, and silence would hide it.
     */
    public function testOpeningItEarlyIsRefused(): void
    {
        $auction = $this->scheduled();

        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('not due to start yet');

        $auction->start($this->at('2026-12-18T11:59:59.000+00:00'));
    }

    /**
     * The message that says "start" is delivered at least once. The second
     * copy must not re-announce an auction that has been running for an hour.
     */
    public function testASecondStartChangesNothingAndAnnouncesNothing(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();

        $auction->start($this->at('2026-12-18T12:30:00.000+00:00'));

        self::assertSame(AuctionStatus::Live, $auction->status());
        self::assertSame(self::OPENS, $auction->startedAt()?->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents());
    }

    public function testAClosedAuctionDoesNotReopen(): void
    {
        $auction = $this->live();
        $auction->close($this->at(self::ENDS));
        $auction->releaseEvents();

        $auction->start($this->at(self::ENDS));

        self::assertSame(AuctionStatus::Closed, $auction->status());
        self::assertSame([], $auction->releaseEvents());
    }

    public function testBiddingEndsAtTheAppointedSecond(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();

        $auction->close($this->at(self::ENDS));

        self::assertSame(AuctionStatus::Closed, $auction->status());
        self::assertSame(self::ENDS, $auction->closedAt()?->format(DATE_RFC3339_EXTENDED));
        self::assertFalse($auction->isTakingBids($this->at(self::ENDS)));

        $events = $auction->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertInstanceOf(AuctionClosed::class, $event);
        self::assertSame('auction.closed', $event::eventName());
        self::assertSame($auction->id()->value, $event->aggregateId());
        self::assertSame(self::ENDS, $event->occurredAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(
            ['auctionId' => $auction->id()->value, 'lotId' => $auction->lotId()->value],
            $event->payload(),
        );
    }

    /**
     * Every extension schedules a fresh close and leaves the old one in
     * flight. This guard is what makes the stale one harmless — and the
     * entire reason a close may be scheduled at a time still allowed to move.
     */
    public function testACloseThatIsNoLongerDueDoesNothing(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();

        $auction->close($this->at('2026-12-18T12:59:59.000+00:00'));

        self::assertSame(AuctionStatus::Live, $auction->status());
        self::assertNull($auction->closedAt());
        self::assertSame([], $auction->releaseEvents());
    }

    public function testASecondCloseAnnouncesNothing(): void
    {
        $auction = $this->live();
        $auction->close($this->at(self::ENDS));
        $auction->releaseEvents();

        $auction->close($this->at('2026-12-18T13:05:00.000+00:00'));

        self::assertSame(self::ENDS, $auction->closedAt()?->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents());
    }

    /**
     * The worker that should have opened it may simply have been down. The
     * sale is over and nothing happened in it; refusing here would leave a
     * row that can never leave "scheduled".
     */
    public function testAnAuctionNobodyOpenedStillCloses(): void
    {
        $auction = $this->scheduled();
        $auction->releaseEvents();

        $auction->close($this->at(self::ENDS));

        self::assertSame(AuctionStatus::Closed, $auction->status());
        self::assertNull($auction->startedAt());
        self::assertCount(1, $auction->releaseEvents());
    }

    public function testAnAuctionThatHasNotOpenedIsNotTakingBids(): void
    {
        self::assertFalse($this->scheduled()->isTakingBids($this->at('2026-12-18T12:30:00.000+00:00')));
    }

    public function testALiveAuctionPastItsEndIsNotTakingBidsEither(): void
    {
        self::assertFalse($this->live()->isTakingBids($this->at(self::ENDS)));
    }

    public function testAMissingAuctionIsNamedByItsId(): void
    {
        $id = AuctionId::generate();

        self::assertStringContainsString($id->value, AuctionNotFound::withId($id)->getMessage());
    }

    private function schedule(): Schedule
    {
        return Schedule::from($this->at(self::OPENS), $this->at(self::ENDS));
    }

    private function scheduledWithIncrement(Money $increment): Auction
    {
        return Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            $increment,
            $this->schedule(),
            null,
            $this->at(self::ANNOUNCED),
        );
    }

    private function scheduled(): Auction
    {
        return Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            $this->schedule(),
            SoftCloseRule::of(60, 60),
            $this->at(self::ANNOUNCED),
        );
    }

    private function live(): Auction
    {
        $auction = $this->scheduled();
        $auction->start($this->at(self::OPENS));

        return $auction;
    }

    private function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }
}
