<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Domain;

use App\Auction\Domain\Event\AuctionExtended;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The answer to sniping, and the rules about the gap between two instants.
 *
 * Without soft-close the winning move is to bid in the last second, which is
 * a contest of network latency rather than of how much anyone wants the lot.
 */
#[CoversClass(SoftCloseRule::class)]
#[CoversClass(Schedule::class)]
#[CoversClass(Auction::class)]
#[CoversClass(AuctionRejected::class)]
#[CoversClass(AuctionExtended::class)]
final class SoftCloseTest extends TestCase
{
    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    public function testABidInsideTheWindowMovesTheEnd(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();

        $auction->extendFor($this->at('2026-12-18T12:59:30.000+00:00'));

        self::assertSame('2026-12-18T13:00:30.000+00:00', $auction->endsAt()->format(DATE_RFC3339_EXTENDED));

        $events = $auction->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertInstanceOf(AuctionExtended::class, $event);
        self::assertSame('auction.extended', $event::eventName());
        self::assertSame($auction->id()->value, $event->aggregateId());
        self::assertSame('2026-12-18T12:59:30.000+00:00', $event->occurredAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(
            [
                'auctionId' => $auction->id()->value,
                'previousEndsAt' => self::ENDS,
                'endsAt' => '2026-12-18T13:00:30.000+00:00',
            ],
            $event->payload(),
        );
    }

    public function testABidOutsideTheWindowChangesNothing(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();

        $auction->extendFor($this->at('2026-12-18T12:58:59.000+00:00'));

        self::assertSame(self::ENDS, $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents());
    }

    public function testTheFirstSecondOfTheWindowAlreadyCounts(): void
    {
        $auction = $this->live();
        $auction->releaseEvents();

        $auction->extendFor($this->at('2026-12-18T12:59:00.000+00:00'));

        self::assertSame('2026-12-18T13:00:00.000+00:00', $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents(), 'An extension landing on the old end is no extension.');
    }

    /**
     * Measured from the bid, not from the old end, so ten bids in the last
     * second buy ten seconds rather than ten extensions.
     */
    public function testExtensionsAreMeasuredFromTheBid(): void
    {
        $auction = $this->live();

        $auction->extendFor($this->at('2026-12-18T12:59:40.000+00:00'));
        $auction->extendFor($this->at('2026-12-18T12:59:41.000+00:00'));

        self::assertSame('2026-12-18T13:00:41.000+00:00', $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * An extension that shortened an auction would be a way to end one early
     * by bidding in it.
     */
    public function testAnExtensionNeverShortensAnAuction(): void
    {
        $auction = $this->liveWith(SoftCloseRule::of(600, 10));
        $auction->releaseEvents();

        // Inside a ten-minute window, but ten seconds from this bid still
        // lands well before the end we already have.
        $auction->extendFor($this->at('2026-12-18T12:55:00.000+00:00'));

        self::assertSame(self::ENDS, $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents());
    }

    public function testASaleWithoutSoftCloseEndsWhenItSaysItEnds(): void
    {
        $auction = $this->liveWith(null);
        $auction->releaseEvents();

        $auction->extendFor($this->at('2026-12-18T12:59:59.000+00:00'));

        self::assertSame(self::ENDS, $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents());
        self::assertNull($auction->softClose());
    }

    public function testAnAuctionIsEndingOnlyInsideTheWindow(): void
    {
        $auction = $this->live();

        self::assertFalse($auction->isEnding($this->at('2026-12-18T12:58:59.000+00:00')));
        self::assertTrue($auction->isEnding($this->at('2026-12-18T12:59:00.000+00:00')));
        self::assertTrue($auction->isEnding($this->at('2026-12-18T12:59:59.000+00:00')));
        self::assertFalse($auction->isEnding($this->at(self::ENDS)), 'Over is not ending.');
    }

    public function testNothingIsEndingBeforeItOpens(): void
    {
        self::assertFalse($this->scheduled()->isEnding($this->at('2026-12-18T12:59:30.000+00:00')));
    }

    public function testASaleWithoutSoftCloseIsNeverEnding(): void
    {
        self::assertFalse($this->liveWith(null)->isEnding($this->at('2026-12-18T12:59:59.000+00:00')));
    }

    public function testAnAuctionNotYetOpenCannotBeExtended(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('scheduled is not taking bids');

        $this->scheduled()->extendFor($this->at('2026-12-18T12:59:30.000+00:00'));
    }

    public function testAClosedAuctionCannotBeExtended(): void
    {
        $auction = $this->live();
        $auction->close($this->at(self::ENDS));

        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('closed is not taking bids');

        $auction->extendFor($this->at('2026-12-18T13:00:01.000+00:00'));
    }

    public function testABidAfterTheEndCannotExtendAnAuctionNobodyClosedYet(): void
    {
        $auction = $this->live();

        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('run out of time');

        $auction->extendFor($this->at(self::ENDS));
    }

    #[DataProvider('impossibleRules')]
    public function testASoftCloseRuleThatWouldDoNothing(int $window, int $extension): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('more than nothing');

        SoftCloseRule::of($window, $extension);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function impossibleRules(): iterable
    {
        yield 'no window' => [0, 60];
        yield 'no extension' => [60, 0];
        yield 'a negative window' => [-1, 60];
        yield 'a negative extension' => [60, -1];
    }

    /**
     * The first instant of the window already counts. With an extension no
     * longer than the window this is invisible — the extension lands before
     * the end anyway — so it takes a generous rule to see the boundary at all.
     */
    public function testTheVeryFirstInstantOfTheWindowAlreadyCounts(): void
    {
        $auction = $this->liveWith(SoftCloseRule::of(60, 90));
        $auction->releaseEvents();

        $auction->extendFor($this->at('2026-12-18T12:59:00.000+00:00'));

        self::assertSame('2026-12-18T13:00:30.000+00:00', $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertCount(1, $auction->releaseEvents());
    }

    /**
     * And an instant before it does not, however generous the extension.
     * Without the window check "a late bid adds time" would quietly mean
     * "any bid adds time".
     */
    public function testAGenerousExtensionStillDoesNothingOutsideTheWindow(): void
    {
        $auction = $this->liveWith(SoftCloseRule::of(30, 300));
        $auction->releaseEvents();

        $auction->extendFor($this->at('2026-12-18T12:59:00.000+00:00'));

        self::assertSame(self::ENDS, $auction->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame([], $auction->releaseEvents());
    }

    public function testTheSmallestUsefulRuleIsAccepted(): void
    {
        $rule = SoftCloseRule::of(1, 1);

        self::assertSame(1, $rule->windowSeconds);
        self::assertSame(1, $rule->extensionSeconds);
    }

    public function testAnAuctionShorterThanAMinuteIsNotAnAuction(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('shorter than 60 seconds');

        Schedule::from($this->at(self::OPENS), $this->at('2026-12-18T12:00:59.000+00:00'));
    }

    public function testExactlyAMinuteIsAllowed(): void
    {
        $schedule = Schedule::from($this->at(self::OPENS), $this->at('2026-12-18T12:01:00.000+00:00'));

        self::assertSame(self::OPENS, $schedule->startsAt->format(DATE_RFC3339_EXTENDED));
    }

    public function testExactlyThirtyDaysIsAllowed(): void
    {
        $schedule = Schedule::from($this->at(self::OPENS), $this->at('2027-01-17T12:00:00.000+00:00'));

        self::assertSame('2027-01-17T12:00:00.000+00:00', $schedule->endsAt->format(DATE_RFC3339_EXTENDED));
    }

    public function testLongerThanThirtyDaysIsAListingNotAnAuction(): void
    {
        $this->expectException(AuctionRejected::class);
        $this->expectExceptionMessage('longer than 2592000 seconds');

        Schedule::from($this->at(self::OPENS), $this->at('2027-01-17T12:00:01.000+00:00'));
    }

    public function testAnEndThatPrecedesItsStartIsRefusedAsTooShort(): void
    {
        $this->expectException(AuctionRejected::class);

        Schedule::from($this->at(self::ENDS), $this->at(self::OPENS));
    }

    /**
     * Named rather than defaulted. A helper taking `?SoftCloseRule $rule = null`
     * and falling back with `??` cannot express "no soft-close" at all: the
     * absence of an argument and the argument null are the same value.
     */
    /**
     * The rule reaches the database as one value, so the writing and the
     * reading of that value are domain behaviour and are tested here. Through
     * Doctrine alone they would be covered only by an integration test, which
     * says whether the mapping works and nothing about what the format is.
     */
    public function testARuleIsWrittenAsOneValueAndReadBackAsItself(): void
    {
        $rule = SoftCloseRule::of(60, 90);

        self::assertSame('60:90', (string) $rule);

        $read = SoftCloseRule::fromString((string) $rule);

        self::assertSame(60, $read->windowSeconds);
        self::assertSame(90, $read->extensionSeconds);
    }

    /**
     * A value object that validates on the way in has to validate on the way
     * out: a row edited by hand must not come back as an object whose
     * invariants never ran.
     */
    #[DataProvider('notRules')]
    public function testWhatIsNotAStoredRule(string $stored): void
    {
        $this->expectException(InvalidArgumentException::class);

        SoftCloseRule::fromString($stored);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notRules(): iterable
    {
        yield 'empty' => [''];
        yield 'words' => ['sixty:ninety'];
        yield 'one number' => ['60'];
        yield 'a missing half' => ['60:'];
        yield 'the other missing half' => [':90'];
        yield 'three numbers' => ['60:90:120'];
        yield 'a negative window' => ['-1:90'];
        yield 'padded' => [' 60:90'];
        // Not a shape problem but a rule problem, and it leaves as the
        // argument error it is: a column holding this is a corrupt row, not a
        // decision the domain is being asked to make.
        yield 'a window of nothing' => ['0:90'];
        yield 'an extension of nothing' => ['60:0'];
    }

    /**
     * Soft-close lengthens an auction; it does not reschedule one.
     */
    public function testAnExtensionLeavesTheStartWhereItWas(): void
    {
        $auction = $this->live();

        $auction->extendFor($this->at('2026-12-18T12:59:30.000+00:00'));

        self::assertSame(self::OPENS, $auction->startsAt()->format(DATE_RFC3339_EXTENDED));
    }

    private function scheduled(): Auction
    {
        return $this->scheduledWith(SoftCloseRule::of(60, 60));
    }

    private function scheduledWith(?SoftCloseRule $rule): Auction
    {
        return Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            Schedule::from($this->at(self::OPENS), $this->at(self::ENDS)),
            $rule,
            $this->at('2026-12-17T09:00:00.000+00:00'),
        );
    }

    private function live(): Auction
    {
        return $this->liveWith(SoftCloseRule::of(60, 60));
    }

    private function liveWith(?SoftCloseRule $rule): Auction
    {
        $auction = $this->scheduledWith($rule);
        $auction->start($this->at(self::OPENS));

        return $auction;
    }

    private function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }
}
