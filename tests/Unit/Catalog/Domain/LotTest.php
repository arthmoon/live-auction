<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Event\LotApproved;
use App\Catalog\Domain\Event\LotRejectedByCurator;
use App\Catalog\Domain\Event\LotSubmittedForReview;
use App\Catalog\Domain\Event\LotWithdrawn;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotDescription;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotStatus;
use App\Catalog\Domain\Model\LotTitle;
use App\Catalog\Domain\Model\RejectionReason;
use App\Catalog\Domain\Model\SellerId;
use App\Shared\Domain\Money\Money;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Lot::class)]
#[CoversClass(LotStatus::class)]
#[CoversClass(LotRejected::class)]
#[CoversClass(LotSubmittedForReview::class)]
#[CoversClass(LotApproved::class)]
#[CoversClass(LotRejectedByCurator::class)]
#[CoversClass(LotWithdrawn::class)]
final class LotTest extends TestCase
{
    private const string AT = '2026-12-17T09:00:00+00:00';

    private const string LATER = '2026-12-17T10:00:00+00:00';

    public function testANewLotIsADraftAndHasToldNobody(): void
    {
        $lot = $this->draft();

        self::assertSame(LotStatus::Draft, $lot->status());
        self::assertNull($lot->submittedAt());
        self::assertNull($lot->decidedAt());
        self::assertNull($lot->rejectionReason());
        self::assertSame([], $lot->releaseEvents(), 'A draft is nobody else\'s business yet.');
    }

    public function testThePriceComesBackAsMoney(): void
    {
        $lot = $this->draft(50000, 75000);

        self::assertTrue($lot->startingPrice()->equals(Money::ofMinor(50000, 'EUR')));
        self::assertTrue($lot->reservePrice()?->equals(Money::ofMinor(75000, 'EUR')) ?? false);
    }

    public function testAReserveIsOptional(): void
    {
        self::assertNull($this->draft(50000)->reservePrice());
    }

    /**
     * A reserve below the start is unreachable from below: bidding opens above
     * it, so it would be satisfied by the first bid and mean nothing.
     */
    public function testAReserveBelowTheStartIsRefused(): void
    {
        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('never be reached from below');

        $this->draft(50000, 49999);
    }

    public function testAReserveEqualToTheStartIsFine(): void
    {
        self::assertTrue($this->draft(50000, 50000)->reservePrice()?->equals(Money::ofMinor(50000, 'EUR')) ?? false);
    }

    public function testAFreeLotIsNotALot(): void
    {
        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('more than nothing');

        $this->draft(0);
    }

    /**
     * Money refuses to compare across currencies, so without this the failure
     * would come out of brick/money talking about itself.
     */
    public function testAReserveInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(LotRejected::class);

        Lot::draft(
            LotId::generate(),
            SellerId::generate(),
            CategoryId::generate(),
            LotTitle::fromString('A perfectly good title'),
            LotDescription::fromString('Long enough to be a description.'),
            Money::ofMinor(50000, 'EUR'),
            Money::ofMinor(60000, 'USD'),
            new DateTimeImmutable(self::AT),
        );
    }

    public function testSubmittingAnnouncesItAndFreezesIt(): void
    {
        $lot = $this->draft();

        $lot->submitForReview(new DateTimeImmutable(self::AT));

        self::assertSame(LotStatus::UnderReview, $lot->status());
        self::assertSame(self::AT, $lot->submittedAt()?->format(DATE_RFC3339));

        $events = $lot->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(LotSubmittedForReview::class, $event);
        self::assertSame('catalog.lot_submitted_for_review', $event::eventName());
        self::assertSame($lot->id()->value, $event->aggregateId());
        self::assertSame(self::AT, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            ['lotId' => $lot->id()->value, 'sellerId' => $lot->sellerId()->value],
            $event->payload(),
        );
    }

    /**
     * Otherwise a review approves text that nobody read.
     */
    public function testALotUnderReviewCannotBeEdited(): void
    {
        $lot = $this->draft();
        $lot->submitForReview(new DateTimeImmutable(self::AT));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('under_review can no longer be edited');

        $this->revise($lot);
    }

    /**
     * Otherwise a seller refreshing an impatient browser sends the same lot to
     * the back of the queue it is already in.
     */
    public function testALotAlreadyUnderReviewCannotBeSubmittedAgain(): void
    {
        $lot = $this->underReview();

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('under_review cannot be submitted for review');

        $lot->submitForReview(new DateTimeImmutable(self::LATER));
    }

    public function testAnApprovedLotIsNotResubmitted(): void
    {
        $lot = $this->underReview();
        $lot->approve(new DateTimeImmutable(self::AT));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('approved cannot be submitted for review');

        $lot->submitForReview(new DateTimeImmutable(self::LATER));
    }

    public function testApprovingAnnouncesIt(): void
    {
        $lot = $this->underReview(50000, 75000);

        $lot->approve(new DateTimeImmutable(self::LATER));

        self::assertSame(LotStatus::Approved, $lot->status());
        self::assertSame(self::LATER, $lot->decidedAt()?->format(DATE_RFC3339));

        $events = $lot->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(LotApproved::class, $events[0]);
        self::assertSame('catalog.lot_approved', $events[0]::eventName());
        self::assertSame($lot->id()->value, $events[0]->aggregateId());
        self::assertSame(self::LATER, $events[0]->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            [
                'lotId' => $lot->id()->value,
                'sellerId' => $lot->sellerId()->value,
                'startingPriceMinor' => 50000,
                'currency' => 'EUR',
                'reservePriceMinor' => 75000,
            ],
            $events[0]->payload(),
        );
    }

    /**
     * Null, and present: "no reserve" is something the listener is told, not
     * something it has to infer from a missing key.
     */
    public function testAnApprovalOfALotWithoutAReserveSaysSo(): void
    {
        $lot = $this->underReview();

        $lot->approve(new DateTimeImmutable(self::LATER));

        $events = $lot->releaseEvents();
        self::assertCount(1, $events);
        $payload = $events[0]->payload();
        self::assertArrayHasKey('reservePriceMinor', $payload);
        self::assertNull($payload['reservePriceMinor']);
    }

    public function testRejectingCarriesTheReasonToWhoeverWillSendTheEmail(): void
    {
        $lot = $this->underReview();

        $lot->reject(RejectionReason::fromString('The photographs do not show the damage described.'), new DateTimeImmutable(self::LATER));

        self::assertSame(LotStatus::Rejected, $lot->status());
        self::assertSame('The photographs do not show the damage described.', $lot->rejectionReason()?->value);

        $events = $lot->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(LotRejectedByCurator::class, $event);
        self::assertSame('catalog.lot_rejected', $event::eventName());
        self::assertSame($lot->id()->value, $event->aggregateId());
        self::assertSame(self::LATER, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            [
                'lotId' => $lot->id()->value,
                'sellerId' => $lot->sellerId()->value,
                'reason' => 'The photographs do not show the damage described.',
            ],
            $event->payload(),
        );
    }

    public function testARejectedLotCanBeFixedAndSentBack(): void
    {
        $lot = $this->underReview();
        $lot->reject(RejectionReason::fromString('The photographs are too dark to judge.'), new DateTimeImmutable(self::AT));
        $lot->releaseEvents();

        $this->revise($lot);
        $lot->submitForReview(new DateTimeImmutable(self::LATER));

        self::assertSame(LotStatus::UnderReview, $lot->status());

        // The old reason goes with the resubmission: showing it next to an
        // attempt nobody has looked at yet is worse than showing nothing.
        self::assertNull($lot->rejectionReason());
        self::assertNull($lot->decidedAt());
    }

    public function testOnlyALotUnderReviewCanBeDecided(): void
    {
        $lot = $this->draft();

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('draft is not waiting for a decision');

        $lot->approve(new DateTimeImmutable(self::AT));
    }

    public function testADecisionIsMadeOnce(): void
    {
        $lot = $this->underReview();
        $lot->approve(new DateTimeImmutable(self::AT));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('approved is not waiting for a decision');

        $lot->reject(RejectionReason::fromString('Changed my mind about it.'), new DateTimeImmutable(self::LATER));
    }

    public function testAnApprovedLotCannotBeEditedBehindTheCuratorsBack(): void
    {
        $lot = $this->underReview();
        $lot->approve(new DateTimeImmutable(self::AT));

        $this->expectException(LotRejected::class);

        $this->revise($lot);
    }

    public function testWithdrawingAnnouncesIt(): void
    {
        $lot = $this->underReview();
        $lot->releaseEvents();

        $lot->withdraw(new DateTimeImmutable(self::LATER));

        self::assertSame(LotStatus::Withdrawn, $lot->status());

        $events = $lot->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(LotWithdrawn::class, $events[0]);
        self::assertSame('catalog.lot_withdrawn', $events[0]::eventName());
        self::assertSame($lot->id()->value, $events[0]->aggregateId());
        self::assertSame(self::LATER, $events[0]->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            ['lotId' => $lot->id()->value, 'sellerId' => $lot->sellerId()->value],
            $events[0]->payload(),
        );
    }

    public function testWithdrawingIsFinal(): void
    {
        $lot = $this->draft();
        $lot->withdraw(new DateTimeImmutable(self::AT));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('already been withdrawn');

        $lot->withdraw(new DateTimeImmutable(self::LATER));
    }

    public function testAWithdrawnLotIsNotEditableEither(): void
    {
        $lot = $this->draft();
        $lot->withdraw(new DateTimeImmutable(self::AT));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('withdrawn can no longer be edited');

        $this->revise($lot);
    }

    public function testALotKnowsWhoseItIs(): void
    {
        $seller = SellerId::generate();

        $lot = Lot::draft(
            LotId::generate(),
            $seller,
            CategoryId::generate(),
            LotTitle::fromString('A perfectly good title'),
            LotDescription::fromString('Long enough to be a description.'),
            Money::ofMinor(50000, 'EUR'),
            null,
            new DateTimeImmutable(self::AT),
        );

        self::assertTrue($lot->isOwnedBy($seller));
        self::assertFalse($lot->isOwnedBy(SellerId::generate()));
    }

    public function testRevisingADraftChangesEverythingAtOnce(): void
    {
        $lot = $this->draft();
        $category = CategoryId::generate();

        $lot->revise(
            $category,
            LotTitle::fromString('A rather better title'),
            LotDescription::fromString('A description that says more than the last one did.'),
            Money::ofMinor(99900, 'EUR'),
            Money::ofMinor(120000, 'EUR'),
        );

        self::assertSame($category->value, $lot->categoryId()->value);
        self::assertSame('A rather better title', $lot->title()->value);
        self::assertTrue($lot->startingPrice()->equals(Money::ofMinor(99900, 'EUR')));
        self::assertTrue($lot->reservePrice()?->equals(Money::ofMinor(120000, 'EUR')) ?? false);
    }

    public function testRevisingCannotSneakAnImpossibleReservePast(): void
    {
        $lot = $this->draft();

        $this->expectException(LotRejected::class);

        $lot->revise(
            CategoryId::generate(),
            LotTitle::fromString('A perfectly good title'),
            LotDescription::fromString('Long enough to be a description.'),
            Money::ofMinor(50000, 'EUR'),
            Money::ofMinor(1, 'EUR'),
        );
    }

    private function draft(int $startingMinor = 50000, ?int $reserveMinor = null): Lot
    {
        return Lot::draft(
            LotId::generate(),
            SellerId::generate(),
            CategoryId::generate(),
            LotTitle::fromString('A perfectly good title'),
            LotDescription::fromString('Long enough to be a description.'),
            Money::ofMinor($startingMinor, 'EUR'),
            null === $reserveMinor ? null : Money::ofMinor($reserveMinor, 'EUR'),
            new DateTimeImmutable(self::AT),
        );
    }

    private function underReview(int $startingMinor = 50000, ?int $reserveMinor = null): Lot
    {
        $lot = $this->draft($startingMinor, $reserveMinor);
        $lot->submitForReview(new DateTimeImmutable(self::AT));
        $lot->releaseEvents();

        return $lot;
    }

    private function revise(Lot $lot): void
    {
        $lot->revise(
            CategoryId::generate(),
            LotTitle::fromString('A rather better title'),
            LotDescription::fromString('A description that says more than the last one did.'),
            Money::ofMinor(60000, 'EUR'),
            null,
        );
    }
}
