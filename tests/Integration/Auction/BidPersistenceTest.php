<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\Bid;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Auction\Domain\Repository\BidRepository;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Bids through Postgres: the price and leader on the auction's row, and the
 * record of every bid in a table of its own.
 */
final class BidPersistenceTest extends KernelTestCase
{
    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    public function testWhatTheNextBidHasToBeatComesBackWithTheAuction(): void
    {
        self::bootKernel();
        $auction = $this->live();
        $leader = BidderId::generate();
        $this->bid($auction, BidderId::generate(), 50000, '2026-12-18T12:10:00.000+00:00');
        $this->bid($auction, $leader, 52500, '2026-12-18T12:20:00.000+00:00');
        $this->auctions()->save($auction);

        $read = $this->reread($auction->id());

        self::assertTrue($read->currentPrice()?->equals(Money::ofMinor(52500, 'EUR')) ?? false);
        self::assertTrue($read->leaderId()?->equals($leader) ?? false, 'As this context\'s BidderId.');
        self::assertSame(2, $read->bidCount());
        self::assertTrue($read->minimumBid()->equals(Money::ofMinor(53500, 'EUR')));
    }

    public function testAnAuctionNobodyBidOnComesBackWithNoPrice(): void
    {
        self::bootKernel();
        $auction = $this->live();
        $this->auctions()->save($auction);

        $read = $this->reread($auction->id());

        self::assertNull($read->currentPrice());
        self::assertNull($read->leaderId());
        self::assertSame(0, $read->bidCount());
    }

    /**
     * The bid is handed over and not written; the flush that writes the
     * auction writes it. One flush, one transaction.
     */
    public function testABidIsWrittenByTheFlushThatWritesItsAuction(): void
    {
        self::bootKernel();
        $auction = $this->live();
        $bidder = BidderId::generate();

        $bid = $this->bid($auction, $bidder, 50000, '2026-12-18T12:10:00.000+00:00');
        self::assertSame(0, $this->rowsFor($auction->id()), 'Added is not written.');

        $this->auctions()->save($auction);

        $bids = $this->rereadBids($auction->id());
        self::assertCount(1, $bids);
        self::assertTrue($bids[0]->id()->equals($bid->id()));
        self::assertTrue($bids[0]->auctionId()->equals($auction->id()));
        self::assertTrue($bids[0]->bidderId()->equals($bidder));
        self::assertTrue($bids[0]->amount()->equals(Money::ofMinor(50000, 'EUR')));
        self::assertSame(1, $bids[0]->sequence());
        self::assertSame('2026-12-18T12:10:00.000+00:00', $bids[0]->placedAt()->format(DATE_RFC3339_EXTENDED));
    }

    public function testTheHistoryComesBackInTheOrderItHappened(): void
    {
        self::bootKernel();
        $auction = $this->live();
        $this->bid($auction, BidderId::generate(), 50000, '2026-12-18T12:10:00.000+00:00');
        $this->bid($auction, BidderId::generate(), 51000, '2026-12-18T12:11:00.000+00:00');
        $this->bid($auction, BidderId::generate(), 60000, '2026-12-18T12:12:00.000+00:00');
        $this->auctions()->save($auction);

        $bids = $this->rereadBids($auction->id());

        self::assertSame([1, 2, 3], array_map(static fn(Bid $bid): int => $bid->sequence(), $bids));
        self::assertSame([50000, 51000, 60000], array_map(static fn(Bid $bid): int => $bid->amount()->minorAmount(), $bids));
    }

    /**
     * The check that the lock did its job. Two copies of one auction, each
     * taking "its" first bid, as two requests would if nothing serialised
     * them: the second is stopped by the table, not by luck.
     */
    public function testTwoBidsCannotBothBeTheFirst(): void
    {
        self::bootKernel();
        $auction = $this->live();
        $this->auctions()->save($auction);
        $this->em()->clear();

        $this->bid($this->auctions()->get($auction->id()), BidderId::generate(), 50000, '2026-12-18T12:10:00.000+00:00');
        $this->em()->flush();

        $stale = $this->live($auction->id());

        $this->expectException(UniqueConstraintViolationException::class);

        $this->bids()->add($stale->placeBid(BidId::generate(), BidderId::generate(), Money::ofMinor(50000, 'EUR'), new DateTimeImmutable('2026-12-18T12:10:00.500+00:00')));
        $this->em()->flush();
    }

    private function live(?AuctionId $id = null): Auction
    {
        $auction = Auction::schedule(
            $id ?? AuctionId::generate(),
            LotId::generate(),
            Terms::startingAt(50000),
            Money::ofMinor(1000, 'EUR'),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            null,
            new DateTimeImmutable('2026-12-17T09:00:00.000+00:00'),
        );
        $auction->start(new DateTimeImmutable(self::OPENS));

        return $auction;
    }

    private function bid(Auction $auction, BidderId $bidder, int $minor, string $at): Bid
    {
        $bid = $auction->placeBid(BidId::generate(), $bidder, Money::ofMinor($minor, 'EUR'), new DateTimeImmutable($at));
        $this->bids()->add($bid);

        return $bid;
    }

    private function reread(AuctionId $id): Auction
    {
        $this->em()->clear();

        return $this->auctions()->get($id);
    }

    /**
     * @return list<Bid>
     */
    private function rereadBids(AuctionId $id): array
    {
        $this->em()->clear();

        return $this->bids()->forAuction($id);
    }

    private function rowsFor(AuctionId $id): int
    {
        $count = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM auction_bids WHERE auction_id = :id', ['id' => $id->value]);
        self::assertIsInt($count);

        return $count;
    }

    private function auctions(): AuctionRepository
    {
        $auctions = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $auctions);

        return $auctions;
    }

    private function bids(): BidRepository
    {
        $bids = self::getContainer()->get(BidRepository::class);
        self::assertInstanceOf(BidRepository::class, $bids);

        return $bids;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
