<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId as AuctionLotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Repository\LotClearanceRepository;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotDescription;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotTitle;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotRepository;
use App\Shared\Contract\IntegrationEvent;
use App\Shared\Domain\Money\Money;
use App\Shared\Infrastructure\Outbox\OutboxRelay;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The first thing in this project that one context says and another hears.
 *
 * A curator approves a lot in Catalog. Nothing in Catalog knows Auction
 * exists, and nothing in Auction imports Catalog — this test is the only
 * file that names both. What connects them is everything in between: the
 * event recorded by the aggregate, the outbox row written with it, the relay,
 * the transport, and a subscriber matching on a name.
 *
 * The transport is in-memory here, so the test plays the consumer by hand:
 * it takes what was sent and delivers it. Everything else is the real thing.
 */
final class LotClearanceAcrossContextsTest extends KernelTestCase
{
    public function testAuctionLearnsThatALotWasApprovedAndLaterWithdrawn(): void
    {
        self::bootKernel();
        $lot = $this->aLotUnderReview();
        $asAuctionSeesIt = AuctionLotId::fromString($lot->id()->value);

        self::assertNull($this->clearances()->forLot($asAuctionSeesIt), 'Nothing heard yet, so nothing known.');

        $lot->approve(new DateTimeImmutable('2026-12-18T10:00:00+00:00'));
        $this->lots()->save($lot);
        $this->deliverEverything();

        $clearance = $this->clearances()->forLot($asAuctionSeesIt);
        self::assertInstanceOf(LotClearance::class, $clearance);
        self::assertTrue($clearance->allowsSale());

        // And on the terms the seller set: the price crossed the boundary
        // inside the event, since Auction has no other way to learn it.
        $terms = $clearance->saleTerms();
        self::assertInstanceOf(SaleTerms::class, $terms);
        self::assertSame($lot->sellerId()->value, $terms->sellerId->value);
        self::assertSame(50000, $terms->startingPrice->minorAmount());
        self::assertSame('EUR', $terms->startingPrice->currency());
        self::assertNull($terms->reservePrice);

        $lot->withdraw(new DateTimeImmutable('2026-12-18T11:00:00+00:00'));
        $this->lots()->save($lot);
        $this->deliverEverything();

        $this->em()->clear();
        self::assertFalse($this->clearances()->forLot($asAuctionSeesIt)?->allowsSale());
    }

    private function aLotUnderReview(): Lot
    {
        $lot = Lot::draft(
            LotId::generate(),
            SellerId::generate(),
            CategoryId::generate(),
            LotTitle::fromString('A perfectly good title'),
            LotDescription::fromString('Long enough to be a description.'),
            Money::ofMinor(50000, 'EUR'),
            null,
            new DateTimeImmutable('2026-12-18T09:00:00+00:00'),
        );
        $lot->submitForReview(new DateTimeImmutable('2026-12-18T09:30:00+00:00'));
        $this->lots()->save($lot);

        return $lot;
    }

    /**
     * Relay, then consume: what a worker would do with the queue.
     */
    private function deliverEverything(): void
    {
        $relay = self::getContainer()->get(OutboxRelay::class);
        self::assertInstanceOf(OutboxRelay::class, $relay);
        $relay->relay();

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $bus = self::getContainer()->get('event.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof IntegrationEvent) {
                // The stamp is what tells the bus this arrived from a
                // transport, so it is handled rather than sent round again.
                $bus->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
            }
        }

        $transport->reset();
    }

    private function lots(): LotRepository
    {
        $lots = self::getContainer()->get(LotRepository::class);
        self::assertInstanceOf(LotRepository::class, $lots);

        return $lots;
    }

    private function clearances(): LotClearanceRepository
    {
        $clearances = self::getContainer()->get(LotClearanceRepository::class);
        self::assertInstanceOf(LotClearanceRepository::class, $clearances);

        return $clearances;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
