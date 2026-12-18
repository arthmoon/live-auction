<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Domain;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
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

    public function testAnApprovedLotMayBeSold(): void
    {
        $lotId = LotId::generate();

        $clearance = LotClearance::granted($lotId, $this->at(self::APPROVED));

        self::assertTrue($clearance->allowsSale());
        self::assertTrue($clearance->lotId()->equals($lotId));
        self::assertSame(self::APPROVED, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    public function testAWithdrawnLotMayNot(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), $this->at(self::APPROVED));

        $clearance->revoke($this->at(self::WITHDRAWN));

        self::assertFalse($clearance->allowsSale());
        self::assertSame(self::WITHDRAWN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * The case all of this exists for. Across a real broker the approval can
     * be delivered a second time, after the withdrawal — and must not put a
     * withdrawn lot back on sale.
     */
    public function testAnApprovalOlderThanTheWithdrawalChangesNothing(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), $this->at(self::APPROVED));
        $clearance->revoke($this->at(self::WITHDRAWN));

        $clearance->grant($this->at(self::APPROVED));

        self::assertFalse($clearance->allowsSale());
        self::assertSame(self::WITHDRAWN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    public function testAWithdrawalOlderThanTheApprovalChangesNothingEither(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), $this->at(self::WITHDRAWN));

        $clearance->revoke($this->at(self::APPROVED));

        self::assertTrue($clearance->allowsSale());
        self::assertSame(self::WITHDRAWN, $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * A tie goes to what was heard first. Arbitrary, but the same answer
     * every time, which a tie needs more than it needs to be right.
     */
    public function testSomethingNoNewerThanWhatIsKnownIsNotHeard(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), $this->at(self::APPROVED));

        $clearance->revoke($this->at(self::APPROVED));

        self::assertTrue($clearance->allowsSale());
    }

    public function testALotCanBeApprovedAgainAfterBeingWithdrawn(): void
    {
        $clearance = LotClearance::granted(LotId::generate(), $this->at(self::APPROVED));
        $clearance->revoke($this->at(self::WITHDRAWN));

        $clearance->grant($this->at('2026-12-18T12:00:00.000+00:00'));

        self::assertTrue($clearance->allowsSale());
        self::assertSame('2026-12-18T12:00:00.000+00:00', $clearance->asOf()->format(DATE_RFC3339_EXTENDED));
    }

    /**
     * Kept, not ignored: the approval may simply be late, and when it turns
     * up it must find something newer than itself already here.
     */
    public function testAWithdrawalHeardFirstIsStillWrittenDown(): void
    {
        $clearance = LotClearance::revoked(LotId::generate(), $this->at(self::WITHDRAWN));

        self::assertFalse($clearance->allowsSale());

        $clearance->grant($this->at(self::APPROVED));

        self::assertFalse($clearance->allowsSale(), 'The late approval is older than the withdrawal.');
    }

    private function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }
}
