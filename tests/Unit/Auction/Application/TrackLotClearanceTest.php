<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Application;

use App\Auction\Application\Subscriber\TrackLotClearance;
use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Shared\Contract\Catalog\CatalogEvents;
use App\Shared\Contract\IntegrationEvent;
use App\Tests\Support\Auction\InMemoryLotClearanceRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Auction listening to Catalog, without ever having met it.
 */
#[CoversClass(TrackLotClearance::class)]
#[CoversClass(IntegrationEvent::class)]
final class TrackLotClearanceTest extends TestCase
{
    private const string APPROVED = '2026-12-18T10:00:00.000+00:00';

    private const string WITHDRAWN = '2026-12-18T11:00:00.000+00:00';

    private const string SELLER = 'c0ffee00-0000-7000-8000-00000000aaaa';

    private InMemoryLotClearanceRepository $clearances;

    private TrackLotClearance $subscriber;

    private LotId $lotId;

    protected function setUp(): void
    {
        $this->clearances = new InMemoryLotClearanceRepository();
        $this->subscriber = new TrackLotClearance($this->clearances);
        $this->lotId = LotId::generate();
    }

    public function testHearingThatALotWasApprovedClearsItForSaleOnTheApprovedTerms(): void
    {
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));

        self::assertTrue($this->clearance()->allowsSale());

        $terms = $this->clearance()->saleTerms();
        self::assertInstanceOf(SaleTerms::class, $terms);
        self::assertSame(self::SELLER, $terms->sellerId->value);
        self::assertSame(50000, $terms->startingPrice->minorAmount());
        self::assertSame('EUR', $terms->startingPrice->currency());
        self::assertSame(75000, $terms->reservePrice?->minorAmount());
    }

    /**
     * A withdrawal says which lot and nothing about prices, and needs to say
     * nothing more.
     */
    public function testAWithdrawalIsUnderstoodWithoutAnyTerms(): void
    {
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));
        ($this->subscriber)(new IntegrationEvent(
            'c0ffee00-0000-7000-8000-000000000003',
            CatalogEvents::LOT_WITHDRAWN,
            1,
            $this->lotId->value,
            ['lotId' => $this->lotId->value, 'sellerId' => self::SELLER],
            new DateTimeImmutable(self::WITHDRAWN),
        ));

        self::assertFalse($this->clearance()->allowsSale());
        self::assertNull($this->clearance()->saleTerms());
    }

    /**
     * The same broken contract as a missing lot id, thrown the same way: an
     * approval whose terms cannot be read must not become a lot that is
     * cleared for sale at a price nobody approved.
     */
    public function testAnApprovalWhoseTermsCannotBeReadIsNotSwallowed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('name a seller');

        try {
            ($this->subscriber)(new IntegrationEvent(
                'c0ffee00-0000-7000-8000-000000000004',
                CatalogEvents::LOT_APPROVED,
                1,
                $this->lotId->value,
                ['lotId' => $this->lotId->value, 'sellerId' => self::SELLER, 'startingPriceMinor' => '50000', 'currency' => 'EUR'],
                new DateTimeImmutable(self::APPROVED),
            ));
        } finally {
            self::assertNull($this->clearances->forLot($this->lotId), 'And nothing was written on the way to failing.');
        }
    }

    public function testHearingThatItWasWithdrawnTakesThatBack(): void
    {
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));
        ($this->subscriber)($this->event(CatalogEvents::LOT_WITHDRAWN, self::WITHDRAWN));

        self::assertFalse($this->clearance()->allowsSale());
    }

    public function testTheSameApprovalDeliveredTwiceIsOneApproval(): void
    {
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));

        self::assertTrue($this->clearance()->allowsSale());
        self::assertSame(self::APPROVED, $this->clearance()->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * At-least-once delivery, the dangerous way round.
     */
    public function testAnApprovalRedeliveredAfterTheWithdrawalDoesNotUndoIt(): void
    {
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));
        ($this->subscriber)($this->event(CatalogEvents::LOT_WITHDRAWN, self::WITHDRAWN));
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));

        self::assertFalse($this->clearance()->allowsSale());
    }

    public function testAWithdrawalThatOvertakesItsApprovalStillWins(): void
    {
        ($this->subscriber)($this->event(CatalogEvents::LOT_WITHDRAWN, self::WITHDRAWN));
        ($this->subscriber)($this->event(CatalogEvents::LOT_APPROVED, self::APPROVED));

        self::assertFalse($this->clearance()->allowsSale());
    }

    /**
     * Almost every event that passes through is somebody else's.
     */
    public function testAnEventThatIsNotAboutLotsIsLetGo(): void
    {
        ($this->subscriber)($this->event('identity.user_registered', self::APPROVED));

        self::assertNull($this->clearances->forLot($this->lotId));
    }

    /**
     * The right name with an unreadable payload is the publisher breaking
     * its contract. Swallowing it would turn that into a lot that
     * mysteriously can never be scheduled.
     */
    public function testAnApprovalThatNamesNoLotIsNotSwallowed(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('catalog.lot_approved arrived without a lotId');

        ($this->subscriber)(new IntegrationEvent(
            'c0ffee00-0000-7000-8000-000000000001',
            CatalogEvents::LOT_APPROVED,
            1,
            $this->lotId->value,
            ['sellerId' => 'whoever'],
            new DateTimeImmutable(self::APPROVED),
        ));
    }

    public function testNorIsOneWhoseLotIdIsNotAnId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ($this->subscriber)(new IntegrationEvent(
            'c0ffee00-0000-7000-8000-000000000002',
            CatalogEvents::LOT_APPROVED,
            1,
            $this->lotId->value,
            ['lotId' => 'not-a-uuid'],
            new DateTimeImmutable(self::APPROVED),
        ));
    }

    private function clearance(): LotClearance
    {
        $clearance = $this->clearances->forLot($this->lotId);
        self::assertInstanceOf(LotClearance::class, $clearance);

        return $clearance;
    }

    private function event(string $name, string $occurredAt): IntegrationEvent
    {
        return new IntegrationEvent(
            'c0ffee00-0000-7000-8000-000000000000',
            $name,
            1,
            $this->lotId->value,
            [
                'lotId' => $this->lotId->value,
                'sellerId' => self::SELLER,
                'startingPriceMinor' => 50000,
                'currency' => 'EUR',
                'reservePriceMinor' => 75000,
            ],
            new DateTimeImmutable($occurredAt),
        );
    }
}
