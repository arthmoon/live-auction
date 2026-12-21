<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\BidRejected;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Auction\Infrastructure\Bidding\PessimisticRowLock;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Strategy B, against Postgres.
 *
 * What a single process can prove about a lock is limited: there is never a
 * second bidder to wait. So this proves the parts that are provable here —
 * that the lock is asked for, that what is decided on is the row and not a
 * copy in memory, and that a failed bid takes everything it wrote with it.
 * Two bids at once is the benchmark's question, and the unique sequence on
 * auction_bids is what answers it if the lock ever fails to.
 */
final class PessimisticRowLockTest extends KernelTestCase
{
    public function testTheAuctionIsLoadedForUpdate(): void
    {
        self::bootKernel(['debug' => true]);
        $id = $this->aLiveAuction();
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();

        $this->lock()->serialize($id, static fn(Auction $auction): null => null);

        $sql = [];

        foreach ($holder->getData() as $queries) {
            self::assertIsArray($queries);

            foreach ($queries as $query) {
                self::assertIsArray($query);
                self::assertIsString($query['sql'] ?? null);
                $sql[] = $query['sql'];
            }
        }

        $locked = array_filter($sql, static fn(string $query): bool => str_contains($query, 'FROM auctions') && str_contains($query, 'FOR UPDATE'));
        self::assertCount(1, $locked, "The auction has to be read FOR UPDATE.\n" . implode("\n", $sql));
    }

    /**
     * An auction already in memory — a long-lived worker, a second bid in one
     * process — must not be decided on as remembered, but as the row now
     * says. The first version of the lock used Doctrine's refresh hint for
     * this, and this test is what showed it throwing on Auction's readonly
     * properties.
     */
    public function testWhatIsDecidedOnIsTheRowNotARememberedCopy(): void
    {
        self::bootKernel();
        $id = $this->aLiveAuction();
        $remembered = $this->auctions()->get($id);
        self::assertNull($remembered->currentPrice());

        // Somebody else's bid, committed behind this process's back.
        $this->em()->getConnection()->executeStatement(
            "UPDATE auctions SET current_price_minor = 60000, bid_count = 1, leader_id = :leader WHERE id = :id",
            ['leader' => BidderId::generate()->value, 'id' => $id->value],
        );

        $minimum = $this->lock()->serialize($id, static fn(Auction $auction): int => $auction->minimumBid()->minorAmount());

        self::assertSame(61000, $minimum);
    }

    /**
     * Whatever was done to the remembered copy without holding the lock is
     * not written: a change made to an auction outside the lock is not one
     * the lock is willing to carry.
     */
    public function testAChangeMadeOutsideTheLockIsNotWritten(): void
    {
        self::bootKernel();
        $id = $this->aLiveAuction();
        $remembered = $this->auctions()->get($id);
        $remembered->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(70000, 'EUR'), new DateTimeImmutable());

        $this->lock()->serialize($id, static function (Auction $auction): void {
            $auction->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(50000, 'EUR'), new DateTimeImmutable());
        });

        $this->em()->clear();
        $read = $this->auctions()->get($id);
        self::assertSame(1, $read->bidCount());
        self::assertSame(50000, $read->currentPrice()?->minorAmount());
    }

    public function testWhatTheWorkChangesIsSaved(): void
    {
        self::bootKernel();
        $id = $this->aLiveAuction();

        $this->lock()->serialize($id, static function (Auction $auction): void {
            $auction->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(50000, 'EUR'), new DateTimeImmutable());
        });

        $this->em()->clear();
        self::assertSame(1, $this->auctions()->get($id)->bidCount());
    }

    /**
     * All or nothing. A bid that fails halfway — after the price moved, before
     * anything else — leaves the auction as it was.
     */
    public function testWorkThatFailsWritesNothing(): void
    {
        self::bootKernel();
        $id = $this->aLiveAuction();

        try {
            $this->lock()->serialize($id, static function (Auction $auction): never {
                $auction->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(50000, 'EUR'), new DateTimeImmutable());

                throw new RuntimeException('the bid fails after the auction changed');
            });
        } catch (RuntimeException $e) {
            // Had the failure been swallowed, the transaction would have
            // committed, and the count below would say so.
            self::assertSame('the bid fails after the auction changed', $e->getMessage());
        }

        $this->em()->clear();
        self::assertSame(0, $this->auctions()->get($id)->bidCount());
        self::assertSame(
            0,
            $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox WHERE aggregate_id = :id AND event_name = 'auction.bid_accepted'", ['id' => $id->value]),
            'Nor was the bid announced.',
        );
    }

    /**
     * A refused bid is an ordinary answer. The first version of this lock
     * used the entity manager's own wrapInTransaction(), which closes the
     * entity manager on any exception — so one refusal left the process
     * unable to use the database through Doctrine at all.
     */
    public function testARefusedBidLeavesTheEntityManagerUsable(): void
    {
        self::bootKernel();
        $id = $this->aLiveAuction();

        try {
            $this->lock()->serialize($id, static function (Auction $auction): void {
                $auction->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(1, 'EUR'), new DateTimeImmutable());
            });
        } catch (BidRejected) {
        }

        self::assertTrue($this->em()->isOpen());
        self::assertSame(0, $this->auctions()->get($id)->bidCount());
    }

    public function testAnAuctionThatIsNotThere(): void
    {
        self::bootKernel();

        $this->expectException(AuctionNotFound::class);

        $this->lock()->serialize(AuctionId::generate(), static fn(Auction $auction): null => null);
    }

    private function aLiveAuction(): AuctionId
    {
        $auction = Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::startingAt(50000),
            Money::ofMinor(1000, 'EUR'),
            Schedule::from(new DateTimeImmutable('-1 hour'), new DateTimeImmutable('+1 hour')),
            null,
            new DateTimeImmutable('-2 hours'),
        );
        $auction->start(new DateTimeImmutable('-1 hour'));
        $this->auctions()->save($auction);
        $this->em()->clear();

        return $auction->id();
    }

    private function lock(): PessimisticRowLock
    {
        $lock = self::getContainer()->get(PessimisticRowLock::class);
        self::assertInstanceOf(PessimisticRowLock::class, $lock);

        return $lock;
    }

    private function auctions(): AuctionRepository
    {
        $auctions = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $auctions);

        return $auctions;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
