<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Application\Command\CloseAuction;
use App\Auction\Application\Command\ScheduleAuction;
use App\Auction\Application\Command\ScheduleAuctionHandler;
use App\Auction\Application\Command\StartAuction;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Auction\Domain\Repository\LotClearanceRepository;
use App\Shared\Contract\IntegrationEvent;
use App\Shared\Infrastructure\Outbox\OutboxRelay;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * From "put this lot on the calendar" to two alarms sitting in the queue.
 *
 * The unit tests cover each piece against a fake of the next. What only this
 * can say is that the pieces are actually joined: that the handler is wired,
 * that its event leaves through the outbox, that the subscriber is on the
 * right bus, and that the two commands it sends are routed to a transport —
 * where a delay means something — rather than handled on the spot.
 */
final class AuctionSchedulingTest extends KernelTestCase
{
    public function testSchedulingAnAuctionLeavesTwoAlarmsInTheQueue(): void
    {
        self::bootKernel();
        $lotId = $this->aClearedLot();
        $startsAt = new DateTimeImmutable('+1 hour');
        $endsAt = new DateTimeImmutable('+2 hours');

        $handler = self::getContainer()->get(ScheduleAuctionHandler::class);
        self::assertInstanceOf(ScheduleAuctionHandler::class, $handler);
        $auctionId = $handler(new ScheduleAuction($lotId->value, $startsAt, $endsAt, 1000, 60, 90));

        $this->relayAndDeliverEvents();

        $queued = array_values($this->transport()->getSent());
        self::assertCount(2, $queued);

        $start = $queued[0];
        self::assertInstanceOf(StartAuction::class, $start->getMessage());
        self::assertSame($auctionId->value, $start->getMessage()->auctionId);
        $this->assertDelayedByAbout(3600, $start);

        $close = $queued[1];
        self::assertInstanceOf(CloseAuction::class, $close->getMessage());
        self::assertSame($auctionId->value, $close->getMessage()->auctionId);
        $this->assertDelayedByAbout(7200, $close);
    }

    /**
     * The handler checks first and says so politely. This is for the two
     * requests that check at the same instant and both find nothing: a rule
     * that only holds when callers take turns is not a rule.
     */
    public function testTheDatabaseItselfRefusesASecondUnfinishedAuctionForALot(): void
    {
        self::bootKernel();
        $lotId = LotId::generate();
        $auctions = $this->auctions();
        $auctions->save($this->anAuctionFor($lotId));

        $this->expectException(UniqueConstraintViolationException::class);

        // Straight to the repository, as a request that lost the race would
        // arrive: past the handler's check, with nothing left to stop it.
        $auctions->save($this->anAuctionFor($lotId));
    }

    private function aClearedLot(): LotId
    {
        $lotId = LotId::generate();

        $clearances = self::getContainer()->get(LotClearanceRepository::class);
        self::assertInstanceOf(LotClearanceRepository::class, $clearances);
        $clearances->save(LotClearance::granted($lotId, Terms::any(), new DateTimeImmutable('-1 day')));

        return $lotId;
    }

    private function anAuctionFor(LotId $lotId): Auction
    {
        return Auction::schedule(
            AuctionId::generate(),
            $lotId,
            Terms::any(),
            Terms::increment(),
            Schedule::from(new DateTimeImmutable('+1 hour'), new DateTimeImmutable('+2 hours')),
            null,
            new DateTimeImmutable(),
        );
    }

    /**
     * What the relay and a worker would do: move events out of the outbox,
     * then hand each one to its subscribers. Whatever the subscribers send in
     * turn is left in the transport for the test to look at.
     */
    private function relayAndDeliverEvents(): void
    {
        $relay = self::getContainer()->get(OutboxRelay::class);
        self::assertInstanceOf(OutboxRelay::class, $relay);
        $relay->relay();

        $events = [];

        foreach ($this->transport()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof IntegrationEvent) {
                $events[] = $envelope->getMessage();
            }
        }

        $this->transport()->reset();

        $bus = self::getContainer()->get('event.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        foreach ($events as $event) {
            $bus->dispatch(new Envelope($event, [new ReceivedStamp('async')]));
        }
    }

    private function assertDelayedByAbout(int $seconds, Envelope $envelope): void
    {
        $delay = $envelope->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delay, 'Without a delay the auction would open the moment it was scheduled.');

        // A generous band: the moments were taken a few lines apart, the bus
        // pads the delay by up to two seconds on purpose, and the point is
        // "an hour from now", not which millisecond.
        self::assertEqualsWithDelta($seconds * 1000, $delay->getDelay(), 10_000);
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function auctions(): AuctionRepository
    {
        $auctions = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $auctions);

        return $auctions;
    }
}
