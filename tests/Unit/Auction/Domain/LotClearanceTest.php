<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Domain;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What Auction remembers of what it heard about a lot, and why a late or
 * repeated message cannot change its mind.
 */
#[CoversClass(LotClearance::class)]
final class LotClearanceTest extends TestCase
{
    private const string APPROVED = '2026-12-18T10:00:00.000+00:00';

    private const string WITHDRAWN = '2026-12-18T11:00:00.000+00:00';

    private const string APPROVED_AGAIN = '2026-12-18T12:00:00.000+00:00';

    public function testAnApprovedLotMayBeSoldOnTheTermsItWasApprovedOn(): void
    {
        $lotId = LotId::generate();
        $terms = Terms::startingAt(50000, 75000);

        $clearance = LotClearance::granted($lotId, $terms, $this->at(self::APPROVED));

        self::assertTrue($clearance->allowsSale());
        self::assertSame($terms, $clearance->saleTerms());
        self::assertTrue($clearance->lotId()->equals($lotId));
        self::assertSame(self::APPROVED, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * One question rather than two: nobody can ask "is it cleared?" and then
     * read terms that have since stopped applying.
     */
    public function testAWithdrawnLotMayNotAndOffersNoTerms(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), Terms::any(), $this->at(self::APPROVED));

        $clearance->revoke($this->at(self::WITHDRAWN));

        self::assertFalse($clearance->allowsSale());
        self::assertNull($clearance->saleTerms());
        self::assertSame(self::WITHDRAWN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * The case all of this exists for. Across a real broker the approval can
     * be delivered a second time, after the withdrawal — and must not put a
     * withdrawn lot back on sale.
     */
    public function testAnApprovalOlderThanTheWithdrawalChangesNothing(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), Terms::any(), $this->at(self::APPROVED));
        $clearance->revoke($this->at(self::WITHDRAWN));

        $clearance->grant(Terms::any(), $this->at(self::APPROVED));

        self::assertFalse($clearance->allowsSale());
        self::assertNull($clearance->saleTerms());
        self::assertSame(self::WITHDRAWN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    public function testAWithdrawalOlderThanTheApprovalChangesNothingEither(): void
    {
        $terms = Terms::any();
        $clearance = LotClearance::granted(LotId::generate(), $terms, $this->at(self::WITHDRAWN));

        $clearance->revoke($this->at(self::APPROVED));

        self::assertTrue($clearance->allowsSale());
        self::assertSame($terms, $clearance->saleTerms());
        self::assertSame(self::WITHDRAWN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * A tie goes to what was heard first. Arbitrary, but the same answer
     * every time, which a tie needs more than it needs to be right.
     */
    public function testAWithdrawalNoNewerThanWhatIsKnownIsNotHeard(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), Terms::any(), $this->at(self::APPROVED));

        $clearance->revoke($this->at(self::APPROVED));

        self::assertTrue($clearance->allowsSale());
    }

    public function testNorIsAnApprovalNoNewerThanWhatIsKnown(): void
    {
        $clearance = LotClearance::revoked(LotId::generate(), $this->at(self::WITHDRAWN));

        $clearance->grant(Terms::any(), $this->at(self::WITHDRAWN));

        self::assertFalse($clearance->allowsSale());
        self::assertNull($clearance->saleTerms());
    }

    /**
     * Withdrawn, revised, approved again: the lot is sold on what was
     * approved last, not on what was approved first.
     */
    public function testALotApprovedAgainIsSoldOnTheNewTerms(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), Terms::startingAt(50000), $this->at(self::APPROVED));
        $clearance->revoke($this->at(self::WITHDRAWN));
        $revised = Terms::startingAt(80000);

        $clearance->grant($revised, $this->at(self::APPROVED_AGAIN));

        self::assertTrue($clearance->allowsSale());
        self::assertSame($revised, $clearance->saleTerms());
        self::assertSame(self::APPROVED_AGAIN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * A stale approval must not smuggle its terms in either.
     */
    public function testAStaleApprovalDoesNotReplaceTheTerms(): void
    {
        $current = Terms::startingAt(80000);
        $clearance = LotClearance::granted(LotId::generate(), $current, $this->at(self::APPROVED_AGAIN));

        $clearance->grant(Terms::startingAt(50000), $this->at(self::APPROVED));

        self::assertSame($current, $clearance->saleTerms());
        self::assertSame(self::APPROVED_AGAIN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * Kept, not ignored: the approval may simply be late, and when it turns
     * up it must find something newer than itself already here.
     */
    public function testAWithdrawalHeardFirstIsStillWrittenDown(): void
    {
        $clearance = LotClearance::revoked(LotId::generate(), $this->at(self::WITHDRAWN));

        self::assertFalse($clearance->allowsSale());
        self::assertNull($clearance->saleTerms());

        $clearance->grant(Terms::any(), $this->at(self::APPROVED));

        self::assertFalse($clearance->allowsSale(), 'The late approval is older than the withdrawal.');
    }

    /**
     * The terms are no longer an offer, but they are still the last thing
     * that was approved — and they are what comes back if the withdrawal
     * turns out to have been the stale message.
     */
    public function testWithdrawingKeepsTheTermsOutOfSightNotOutOfMind(): void
    {
        $terms = Terms::any();
        $clearance = LotClearance::granted(LotId::generate(), $terms, $this->at(self::APPROVED));
        $clearance->revoke($this->at(self::WITHDRAWN));
        self::assertNull($clearance->saleTerms());

        $again = Terms::startingAt(60000);
        $clearance->grant($again, $this->at(self::APPROVED_AGAIN));

        self::assertInstanceOf(SaleTerms::class, $clearance->saleTerms());
    }

    private function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }
}
