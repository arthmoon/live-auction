<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Application;

use App\Auction\Application\Command\CloseAuction;
use App\Auction\Application\Command\StartAuction;
use App\Auction\Application\Subscriber\KeepAuctionTime;
use App\Auction\Domain\Model\AuctionId;
use App\Shared\Contract\Auction\AuctionEvents;
use App\Shared\Contract\IntegrationEvent;
use App\Tests\Support\Catalog\CollectingBus;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The alarm clock: set when an auction is scheduled, reset when its end moves.
 */
#[CoversClass(KeepAuctionTime::class)]
final class KeepAuctionTimeTest extends TestCase
{
    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    private CollectingBus $bus;

    private KeepAuctionTime $subscriber;

    private string $auctionId;

    protected function setUp(): void
    {
        $this->bus = new CollectingBus();
        $this->subscriber = new KeepAuctionTime($this->bus);
        $this->auctionId = AuctionId::generate()->value;
    }

    public function testAScheduledAuctionGetsAnAlarmForItsStartAndOneForItsEnd(): void
    {
        ($this->subscriber)($this->event(AuctionEvents::SCHEDULED, ['startsAt' => self::OPENS, 'endsAt' => self::ENDS]));

        self::assertCount(2, $this->bus->scheduled);

        $start = $this->bus->scheduled[0];
        self::assertInstanceOf(StartAuction::class, $start['command']);
        self::assertSame($this->auctionId, $start['command']->auctionId);
        self::assertSame(self::OPENS, $start['at']->format(DATE_RFC3339_EXTENDED));

        $close = $this->bus->scheduled[1];
        self::assertInstanceOf(CloseAuction::class, $close['command']);
        self::assertSame($this->auctionId, $close['command']->auctionId);
        self::assertSame(self::ENDS, $close['at']->format(DATE_RFC3339_EXTENDED));

        self::assertSame([], $this->bus->dispatched, 'Nothing is to happen now.');
    }

    /**
     * Soft-close needs no code of its own: a new end gets a new alarm. The
     * old one still rings, and the aggregate ignores it.
     */
    public function testAnExtendedAuctionGetsANewAlarmForItsNewEnd(): void
    {
        ($this->subscriber)($this->event(AuctionEvents::EXTENDED, [
            'previousEndsAt' => self::ENDS,
            'endsAt' => '2026-12-18T13:01:00.000+00:00',
        ]));

        self::assertCount(1, $this->bus->scheduled);
        self::assertInstanceOf(CloseAuction::class, $this->bus->scheduled[0]['command']);
        self::assertSame($this->auctionId, $this->bus->scheduled[0]['command']->auctionId);
        self::assertSame('2026-12-18T13:01:00.000+00:00', $this->bus->scheduled[0]['at']->format(DATE_RFC3339_EXTENDED));
    }

    public function testEventsThatMoveNoClockSetNoAlarm(): void
    {
        ($this->subscriber)($this->event('auction.started', ['endsAt' => self::ENDS]));
        ($this->subscriber)($this->event('catalog.lot_approved', ['lotId' => 'whichever']));

        self::assertSame([], $this->bus->scheduled);
    }

    /**
     * Skipping would leave an auction with no alarm and no trace of why.
     */
    public function testAScheduleWithoutAnEndIsNotSkipped(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('auction.scheduled arrived without endsAt');

        ($this->subscriber)($this->event(AuctionEvents::SCHEDULED, ['startsAt' => self::OPENS]));
    }

    public function testNorIsOneWhoseStartIsNotAMoment(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('auction.scheduled arrived with an unreadable startsAt');

        ($this->subscriber)($this->event(AuctionEvents::SCHEDULED, ['startsAt' => 'soon', 'endsAt' => self::ENDS]));
    }

    public function testAnExtensionWithoutANewEndIsNotSkippedEither(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('auction.extended arrived without endsAt');

        ($this->subscriber)($this->event(AuctionEvents::EXTENDED, ['previousEndsAt' => self::ENDS]));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function event(string $name, array $payload): IntegrationEvent
    {
        return new IntegrationEvent(
            'c0ffee00-0000-7000-8000-000000000000',
            $name,
            1,
            $this->auctionId,
            $payload,
            new DateTimeImmutable('2026-12-17T09:00:00+00:00'),
        );
    }
}
