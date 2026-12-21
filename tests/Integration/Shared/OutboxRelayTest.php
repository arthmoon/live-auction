<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Shared\Contract\IntegrationEvent;
use App\Shared\Infrastructure\Outbox\OutboxMessage;
use App\Shared\Infrastructure\Outbox\OutboxPublisher;
use App\Shared\Infrastructure\Outbox\OutboxRelay;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Writing an event down was a promise to deliver it. This is the delivery.
 */
final class OutboxRelayTest extends KernelTestCase
{
    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    public function testEventsGoOutInTheOrderTheyWereWritten(): void
    {
        self::bootKernel();
        $id = $this->anAuctionWithFourEvents();

        self::assertSame(4, $this->relay()->relay());

        $sent = $this->sent();
        self::assertSame(
            ['auction.scheduled', 'auction.started', 'auction.bid_accepted', 'auction.extended'],
            array_map(static fn(IntegrationEvent $event): string => $event->name, $sent),
        );
        self::assertSame(4, $this->published($id));
    }

    /**
     * What crosses the boundary is the wire form, not the event class: a
     * name, a version and plain data, exactly as another service would get.
     */
    public function testWhatGoesOutIsTheWireFormOfTheEvent(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $lotId = LotId::generate();
        $this->repository()->save($this->auction($id, $lotId));

        $this->relay()->relay();

        $sent = $this->sent();
        self::assertCount(1, $sent);
        self::assertSame('auction.scheduled', $sent[0]->name);
        self::assertSame(1, $sent[0]->schemaVersion);
        self::assertSame($id->value, $sent[0]->aggregateId);
        self::assertSame($lotId->value, $sent[0]->payload['lotId'] ?? null);
        self::assertSame('2026-12-17T09:00:00.000+00:00', $sent[0]->occurredAt->format(DATE_RFC3339_EXTENDED));
        self::assertNotSame('', $sent[0]->eventId);
    }

    public function testWhatHasGoneOutDoesNotGoOutAgain(): void
    {
        self::bootKernel();
        $this->anAuctionWithFourEvents();

        $this->relay()->relay();

        self::assertSame(0, $this->relay()->relay());
        self::assertCount(4, $this->sent());
    }

    public function testAPassTakesNoMoreThanItWasAskedTo(): void
    {
        self::bootKernel();
        $this->anAuctionWithFourEvents();

        self::assertSame(3, $this->relay()->relay(3));
        self::assertSame(1, $this->relay()->relay(3));

        self::assertSame(
            ['auction.scheduled', 'auction.started', 'auction.bid_accepted', 'auction.extended'],
            array_map(static fn(IntegrationEvent $event): string => $event->name, $this->sent()),
            'Two passes, one order.',
        );
    }

    /**
     * All or nothing. Half a batch marked as published would be a batch whose
     * order depends on where it failed.
     */
    public function testARefusedEventTakesTheWholePassBackWithIt(): void
    {
        self::bootKernel();
        $id = $this->anAuctionWithFourEvents();

        $failing = new OutboxRelay($this->em(), $this->aPublisherThatFailsOnTheSecond(), $this->clock());

        try {
            $failing->relay();
            self::fail('The publisher refused; the relay must not swallow that.');
        } catch (RuntimeException $e) {
            self::assertSame('transport is down', $e->getMessage());
        }

        self::assertSame(0, $this->published($id), 'Including the one that had gone through.');

        // And nothing was left behind in memory claiming otherwise: the next
        // pass publishes all four, the first one included.
        self::assertSame(4, $this->relay()->relay());
        self::assertSame(4, $this->published($id));
    }

    /**
     * Through the application, not around it. The first version of this test
     * executed the command object directly and passed, while the same command
     * crashed on start in the container: it is the application that asks a
     * command which signals it wants, and that question was what failed.
     */
    public function testTheCommandMakesOnePassWhenAskedTo(): void
    {
        $kernel = self::bootKernel();
        $id = $this->anAuctionWithFourEvents();

        $application = new Application($kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'app:outbox:relay', '--once' => true, '--batch' => '2']);

        self::assertSame(0, $status, $tester->getDisplay());
        self::assertSame(2, $this->published($id));
    }

    /**
     * What a long-running relay would otherwise keep: in development every
     * query, with its backtrace, held for the profiler. After a pass the
     * command hands everything resettable back, the way a queue worker does
     * between messages.
     */
    public function testAPassLeavesNothingBehindToAccumulate(): void
    {
        $kernel = self::bootKernel(['debug' => true]);
        $this->anAuctionWithFourEvents();

        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        self::assertNotSame([], $holder->getData(), 'Saving the auction ran queries, and they were recorded.');

        $application = new Application($kernel);
        $application->setAutoExit(false);
        new ApplicationTester($application)->run(['command' => 'app:outbox:relay', '--once' => true]);

        self::assertSame([], $holder->getData());
    }

    private function anAuctionWithFourEvents(): AuctionId
    {
        $id = AuctionId::generate();
        $auction = $this->auction($id, LotId::generate());
        $auction->start(new DateTimeImmutable(self::OPENS));
        $auction->placeBid(BidId::generate(), BidderId::generate(), $auction->minimumBid(), new DateTimeImmutable('2026-12-18T12:59:30.000+00:00'));
        $this->repository()->save($auction);

        return $id;
    }

    private function auction(AuctionId $id, LotId $lotId): Auction
    {
        return Auction::schedule(
            $id,
            $lotId,
            Terms::any(),
            Terms::increment(),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            SoftCloseRule::of(60, 90),
            new DateTimeImmutable('2026-12-17T09:00:00.000+00:00'),
        );
    }

    private function aPublisherThatFailsOnTheSecond(): OutboxPublisher
    {
        return new class implements OutboxPublisher {
            private int $seen = 0;

            public function publish(OutboxMessage $message): void
            {
                if (2 === ++$this->seen) {
                    throw new RuntimeException('transport is down');
                }
            }
        };
    }

    /**
     * @return list<IntegrationEvent>
     */
    private function sent(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $events = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof IntegrationEvent) {
                $events[] = $message;
            }
        }

        return $events;
    }

    private function published(AuctionId $id): int
    {
        $count = $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM outbox WHERE aggregate_id = :id AND published_at IS NOT NULL',
            ['id' => $id->value],
        );
        self::assertIsInt($count);

        return $count;
    }

    private function relay(): OutboxRelay
    {
        $relay = self::getContainer()->get(OutboxRelay::class);
        self::assertInstanceOf(OutboxRelay::class, $relay);

        return $relay;
    }

    private function clock(): ClockInterface
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);

        return $clock;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function repository(): AuctionRepository
    {
        $repository = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $repository);

        return $repository;
    }
}
