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
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Events leave an aggregate in the transaction that saves it, or not at all.
 *
 * Until this existed, every aggregate in the project recorded its events with
 * care and nothing ever read them: the recording was tested, the delivery was
 * assumed. An auction stands in for all of them here, because the mechanism
 * does not care which aggregate it drains.
 */
final class OutboxTest extends KernelTestCase
{
    private const string ANNOUNCED = '2026-12-17T09:00:00.000+00:00';

    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    public function testSavingAnAggregateWritesDownWhatItRecorded(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $lotId = LotId::generate();

        $this->repository()->save($this->auction($id, $lotId));

        $rows = $this->rows($id);
        self::assertCount(1, $rows);
        self::assertSame('auction.scheduled', $rows[0]['event_name']);
        self::assertSame(1, $rows[0]['schema_version']);
        self::assertNull($rows[0]['published_at'], 'Written is not yet delivered.');
        self::assertSame(self::ANNOUNCED, new DateTimeImmutable($rows[0]['occurred_at'])->format(DATE_RFC3339_EXTENDED));
        // JSONB keeps its own key order, so the payload comes back with the
        // same fields in a different sequence — nothing downstream may read
        // meaning into the order of a payload's keys. Sorted before comparing
        // rather than compared loosely: an assertEquals here was rewritten to
        // assertSame by Rector, which is right about strictness in general
        // and was wrong about this.
        $payload = $rows[0]['payload'];
        ksort($payload);

        self::assertSame(
            [
                'auctionId' => $id->value,
                'bidIncrementMinor' => 1000,
                'currency' => 'EUR',
                'endsAt' => self::ENDS,
                'lotId' => $lotId->value,
                'startingPriceMinor' => 50000,
                'startsAt' => self::OPENS,
            ],
            $payload,
        );
    }

    /**
     * Otherwise the next save of the same object would announce it again.
     */
    public function testAnAggregateIsLeftWithNothingToRepeat(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $auction = $this->auction($id, LotId::generate());

        $this->repository()->save($auction);
        self::assertFalse($auction->hasRecordedEvents());

        $this->repository()->save($auction);
        self::assertCount(1, $this->rows($id));
    }

    /**
     * The sequence is assigned by the database in the order rows were
     * written, and the order they are written in is the order they were
     * recorded. That chain is what lets a consumer trust the numbers.
     */
    public function testEventsKeepTheOrderTheyHappenedIn(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $auction = $this->auction($id, LotId::generate());
        $this->repository()->save($auction);

        $auction->start(new DateTimeImmutable(self::OPENS));
        $auction->placeBid(BidId::generate(), BidderId::generate(), $auction->minimumBid(), new DateTimeImmutable('2026-12-18T12:59:30.000+00:00'));
        $this->repository()->save($auction);

        $rows = $this->rows($id);
        self::assertCount(4, $rows);
        self::assertSame(
            ['auction.scheduled', 'auction.started', 'auction.bid_accepted', 'auction.extended'],
            array_column($rows, 'event_name'),
        );
        self::assertLessThan($rows[1]['seq'], $rows[0]['seq']);
        self::assertLessThan($rows[2]['seq'], $rows[1]['seq']);
        self::assertLessThan($rows[3]['seq'], $rows[2]['seq']);
    }

    /**
     * The reason for all of it. An event that survives the rollback of the
     * change it describes is an announcement of something that did not
     * happen.
     */
    public function testAChangeThatIsRolledBackTakesItsEventsWithIt(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $connection = $this->connection();

        $connection->beginTransaction();
        $this->repository()->save($this->auction($id, LotId::generate()));
        self::assertCount(1, $this->rows($id), 'Visible inside the transaction that wrote it.');
        $connection->rollBack();

        self::assertSame([], $this->rows($id));
        self::assertSame(
            0,
            $connection->fetchOne('SELECT COUNT(*) FROM auctions WHERE id = :id', ['id' => $id->value]),
            'And the auction went with them: one transaction, one fate.',
        );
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
            new DateTimeImmutable(self::ANNOUNCED),
        );
    }

    /**
     * Read with SQL rather than through the entity, so that what is asserted
     * is the row and not Doctrine's memory of having written it.
     *
     * @return list<array{seq: int, event_name: string, schema_version: int, payload: array<mixed>, occurred_at: string, published_at: ?string}>
     */
    private function rows(AuctionId $id): array
    {
        $rows = [];

        $result = $this->connection()->fetchAllAssociative(
            'SELECT seq, event_name, schema_version, payload, occurred_at, published_at
               FROM outbox WHERE aggregate_id = :id ORDER BY seq',
            ['id' => $id->value],
        );

        foreach ($result as $row) {
            $seq = $row['seq'] ?? null;
            $eventName = $row['event_name'] ?? null;
            $schemaVersion = $row['schema_version'] ?? null;
            $json = $row['payload'] ?? null;
            $occurredAt = $row['occurred_at'] ?? null;
            $publishedAt = $row['published_at'] ?? null;

            self::assertIsInt($seq);
            self::assertIsString($eventName);
            self::assertIsInt($schemaVersion);
            self::assertIsString($json);
            self::assertIsString($occurredAt);
            self::assertTrue(null === $publishedAt || \is_string($publishedAt));

            $payload = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);

            $rows[] = [
                'seq' => $seq,
                'event_name' => $eventName,
                'schema_version' => $schemaVersion,
                'payload' => $payload,
                'occurred_at' => $occurredAt,
                'published_at' => $publishedAt,
            ];
        }

        return $rows;
    }

    private function connection(): Connection
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em->getConnection();
    }

    private function repository(): AuctionRepository
    {
        $repository = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $repository);

        return $repository;
    }
}
