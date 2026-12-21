<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\AuctionStatus;
use App\Auction\Domain\Model\BidderId;
use App\Auction\Domain\Model\BidId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SoftCloseRule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The aggregate through Postgres and three custom types.
 *
 * The unit tests build auctions with a constructor; Doctrine does not. It
 * fills properties by reflection, so everything the constructor would have
 * guaranteed is guaranteed here only by the mapping being right — which is
 * exactly the thing a unit test cannot say anything about.
 */
final class AuctionPersistenceTest extends KernelTestCase
{
    private const string ANNOUNCED = '2026-12-17T09:00:00.000+00:00';

    private const string OPENS = '2026-12-18T12:00:00.000+00:00';

    private const string ENDS = '2026-12-18T13:00:00.000+00:00';

    public function testAnAuctionComesBackAsItself(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $lotId = LotId::generate();

        $this->save($this->auction($id, $lotId, SoftCloseRule::of(60, 90)));
        $read = $this->reread($id);

        self::assertTrue($read->id()->equals($id));
        self::assertTrue($read->lotId()->equals($lotId), 'And as this context\'s LotId, not Catalog\'s.');
        self::assertSame(AuctionStatus::Scheduled, $read->status());
        self::assertSame(self::OPENS, $read->startsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(self::ENDS, $read->endsAt()->format(DATE_RFC3339_EXTENDED));
        self::assertSame(self::ANNOUNCED, $read->scheduledAt()->format(DATE_RFC3339_EXTENDED));
        self::assertNull($read->startedAt());
        self::assertNull($read->closedAt());
    }

    /**
     * The rule travels as one value. A pair of columns could come back half
     * set; a single NULL cannot.
     */
    public function testTheSoftCloseRuleSurvivesTheRoundTrip(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();

        $this->save($this->auction($id, LotId::generate(), SoftCloseRule::of(45, 120)));
        $rule = $this->reread($id)->softClose();

        self::assertInstanceOf(SoftCloseRule::class, $rule);
        self::assertSame(45, $rule->windowSeconds);
        self::assertSame(120, $rule->extensionSeconds);
    }

    /**
     * Four columns and a custom type. An auction is run on these, so one of
     * them coming back as something else is a sale on terms nobody approved.
     */
    public function testTheTermsOfTheSaleSurviveTheRoundTrip(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $terms = Terms::startingAt(50000, 75000);

        $this->save(Auction::schedule(
            $id,
            LotId::generate(),
            $terms,
            Money::ofMinor(2500, 'EUR'),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            null,
            new DateTimeImmutable(self::ANNOUNCED),
        ));
        $read = $this->reread($id);

        self::assertTrue($read->sellerId()->equals($terms->sellerId), 'As this context\'s SellerId.');
        self::assertTrue($read->startingPrice()->equals(Money::ofMinor(50000, 'EUR')));
        self::assertTrue($read->reservePrice()?->equals(Money::ofMinor(75000, 'EUR')) ?? false);
        self::assertTrue($read->bidIncrement()->equals(Money::ofMinor(2500, 'EUR')));
    }

    public function testAnAuctionWithoutAReserveComesBackWithout(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();

        $this->save($this->auction($id, LotId::generate(), null));

        self::assertNull($this->reread($id)->reservePrice());
    }

    public function testAnAuctionWithoutSoftCloseComesBackWithout(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();

        $this->save($this->auction($id, LotId::generate(), null));

        self::assertNull($this->reread($id)->softClose());
    }

    /**
     * Opening, extending and closing all change columns. A mapping that is
     * wrong about any of them loses the change silently.
     */
    public function testTheWholeLifeOfAnAuctionIsWrittenDown(): void
    {
        self::bootKernel();
        $id = AuctionId::generate();
        $auction = $this->auction($id, LotId::generate(), SoftCloseRule::of(60, 90));

        $auction->start(new DateTimeImmutable(self::OPENS));
        $auction->placeBid(BidId::generate(), BidderId::generate(), $auction->minimumBid(), new DateTimeImmutable('2026-12-18T12:59:30.000+00:00'));
        $this->save($auction);

        $read = $this->reread($id);
        self::assertSame(AuctionStatus::Live, $read->status());
        self::assertSame(self::OPENS, $read->startedAt()?->format(DATE_RFC3339_EXTENDED));
        self::assertSame('2026-12-18T13:01:00.000+00:00', $read->endsAt()->format(DATE_RFC3339_EXTENDED));

        $read->close(new DateTimeImmutable('2026-12-18T13:01:00.000+00:00'));
        $this->save($read);

        $closed = $this->reread($id);
        self::assertSame(AuctionStatus::Closed, $closed->status());
        self::assertSame('2026-12-18T13:01:00.000+00:00', $closed->closedAt()?->format(DATE_RFC3339_EXTENDED));
    }

    public function testAskingForAnAuctionThatIsNotThere(): void
    {
        self::bootKernel();

        $this->expectException(AuctionNotFound::class);

        $this->repository()->get(AuctionId::generate());
    }

    private function auction(AuctionId $id, LotId $lotId, ?SoftCloseRule $rule): Auction
    {
        return Auction::schedule(
            $id,
            $lotId,
            Terms::any(),
            Terms::increment(),
            Schedule::from(new DateTimeImmutable(self::OPENS), new DateTimeImmutable(self::ENDS)),
            $rule,
            new DateTimeImmutable(self::ANNOUNCED),
        );
    }

    private function save(Auction $auction): void
    {
        $this->repository()->save($auction);
    }

    /**
     * Read back through a cleared identity map, so that what comes back is
     * the row and not the object that was just written.
     */
    private function reread(AuctionId $id): Auction
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();

        return $this->repository()->get($id);
    }

    private function repository(): AuctionRepository
    {
        $repository = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $repository);

        return $repository;
    }
}
