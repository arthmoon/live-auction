<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Event\RecoveryCodeUsed;
use App\Identity\Domain\Event\TwoFactorDisabled;
use App\Identity\Domain\Event\TwoFactorEnabled;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Exception\TwoFactorFailure;
use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Domain\Model\RecoveryCodes;
use App\Identity\Domain\Model\SealedSecret;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\TwoFactorId;
use App\Identity\Domain\Model\UserId;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TwoFactor::class)]
#[CoversClass(TwoFactorFailed::class)]
#[CoversClass(TwoFactorEnabled::class)]
#[CoversClass(TwoFactorDisabled::class)]
#[CoversClass(RecoveryCodeUsed::class)]
final class TwoFactorTest extends TestCase
{
    private const string AT = '2026-12-17T09:00:00+00:00';

    private const int STEP = 58000000;

    /**
     * Scanning a QR code proves nothing: it does not show that the phone and
     * the server will agree on a number. Switching the factor on here would
     * lock out everyone whose scan went wrong.
     */
    public function testEnrolmentStartsSwitchedOff(): void
    {
        $twoFactor = $this->enrolling();

        self::assertFalse($twoFactor->isConfirmed());
        self::assertNull($twoFactor->confirmedAt());
        self::assertSame(0, $twoFactor->recoveryCodes()->total());
        self::assertSame([], $twoFactor->releaseEvents());
    }

    public function testConfirmingSwitchesItOnAndHandsOverTheCodes(): void
    {
        $twoFactor = $this->enrolling();
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);

        $twoFactor->confirm(self::STEP, self::STEP, $codes, new DateTimeImmutable(self::AT));

        self::assertTrue($twoFactor->isConfirmed());
        self::assertSame(self::AT, $twoFactor->confirmedAt()?->format(DATE_RFC3339));
        self::assertSame(10, $twoFactor->recoveryCodes()->remaining());

        $events = $twoFactor->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(TwoFactorEnabled::class, $event);
        self::assertSame('identity.two_factor_enabled', $event::eventName());
        self::assertSame($twoFactor->userId()->value, $event->aggregateId());
        self::assertSame(self::AT, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(['userId' => $twoFactor->userId()->value], $event->payload());
    }

    public function testConfirmingNeedsACodeInsideTheWindow(): void
    {
        $twoFactor = $this->enrolling();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('outside the accepted time window');

        $twoFactor->confirm(self::STEP - 2, self::STEP, $this->ten(), new DateTimeImmutable(self::AT));
    }

    public function testConfirmingTwiceIsRefused(): void
    {
        $twoFactor = $this->confirmed();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already confirmed');

        $twoFactor->confirm(self::STEP + 1, self::STEP + 1, $this->ten(), new DateTimeImmutable(self::AT));
    }

    public function testOneStepOfDriftEitherWayIsAccepted(): void
    {
        foreach ([-1, 0, 1] as $drift) {
            $twoFactor = $this->enrolling();
            $twoFactor->acceptStep(self::STEP + $drift, self::STEP);

            self::assertSame(self::STEP + $drift, $twoFactor->lastAcceptedStep());
        }
    }

    public function testTwoStepsOfDriftIsRefused(): void
    {
        $twoFactor = $this->enrolling();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('outside the accepted time window');

        $twoFactor->acceptStep(self::STEP + 2, self::STEP);
    }

    public function testACodeWorksOnlyOnce(): void
    {
        $twoFactor = $this->enrolling();
        $twoFactor->acceptStep(self::STEP, self::STEP);

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already been accepted');

        $twoFactor->acceptStep(self::STEP, self::STEP);
    }

    /**
     * Not just the one code: everything up to it. An authenticator shows the
     * same digits for a whole step and the window reaches backwards, so a code
     * read over someone's shoulder would otherwise stay usable.
     */
    public function testEveryStepUpToTheLastAcceptedOneIsSpent(): void
    {
        $twoFactor = $this->enrolling();
        $twoFactor->acceptStep(self::STEP, self::STEP);

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already been accepted');

        // Still inside the window, and still older than what we have honoured.
        $twoFactor->acceptStep(self::STEP - 1, self::STEP);
    }

    public function testTheNextStepIsAcceptedAfterOneWasSpent(): void
    {
        $twoFactor = $this->enrolling();
        $twoFactor->acceptStep(self::STEP, self::STEP);

        $twoFactor->acceptStep(self::STEP + 1, self::STEP + 1);

        self::assertSame(self::STEP + 1, $twoFactor->lastAcceptedStep());
    }

    public function testARecoveryCodeIsSpentAndAnnounced(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $twoFactor = $this->confirmed($codes);
        $twoFactor->releaseEvents();

        $twoFactor->useRecoveryCode($codes[0], new DateTimeImmutable(self::AT));

        self::assertSame(9, $twoFactor->recoveryCodes()->remaining());

        $events = $twoFactor->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(RecoveryCodeUsed::class, $event);
        self::assertSame('identity.recovery_code_used', $event::eventName());
        self::assertSame($twoFactor->userId()->value, $event->aggregateId());
        self::assertSame(self::AT, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            ['userId' => $twoFactor->userId()->value, 'remaining' => 9],
            $event->payload(),
        );
    }

    public function testSwitchingItOffIsAnnouncedBeforeTheRowGoesAway(): void
    {
        $twoFactor = $this->confirmed();
        $twoFactor->releaseEvents();

        $twoFactor->disable(new DateTimeImmutable(self::AT));

        $events = $twoFactor->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(TwoFactorDisabled::class, $event);
        self::assertSame('identity.two_factor_disabled', $event::eventName());
        self::assertSame($twoFactor->userId()->value, $event->aggregateId());
        self::assertSame(self::AT, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(['userId' => $twoFactor->userId()->value], $event->payload());
    }

    public function testARecoveryCodeCannotBeSpentTwice(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $twoFactor = $this->confirmed($codes);
        $twoFactor->useRecoveryCode($codes[0], new DateTimeImmutable(self::AT));

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('No unused recovery code');

        $twoFactor->useRecoveryCode($codes[0], new DateTimeImmutable(self::AT));
    }

    public function testACodeFromSomewhereElseIsRefused(): void
    {
        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('No unused recovery code');

        $this->confirmed()->useRecoveryCode(RecoveryCode::generate(), new DateTimeImmutable(self::AT));
    }

    public function testRecoveryCodesDoNotExistBeforeConfirmation(): void
    {
        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('has not been confirmed');

        $this->enrolling()->useRecoveryCode(RecoveryCode::generate(), new DateTimeImmutable(self::AT));
    }

    /**
     * The three buckets are what the HTTP layer answers from, so which bucket a
     * failure lands in is a decision and not an implementation detail.
     */
    public function testFailuresSayHowMuchMayBeTold(): void
    {
        self::assertSame(TwoFactorFailure::Code, TwoFactorFailed::badCode()->failure);
        self::assertSame(TwoFactorFailure::Code, TwoFactorFailed::codeAlreadyUsed()->failure);
        self::assertSame(TwoFactorFailure::Code, TwoFactorFailed::outsideWindow()->failure);
        self::assertSame(TwoFactorFailure::Code, TwoFactorFailed::noSuchRecoveryCode()->failure);
        self::assertSame(TwoFactorFailure::State, TwoFactorFailed::notEnrolled()->failure);
        self::assertSame(TwoFactorFailure::State, TwoFactorFailed::notConfirmed()->failure);
        self::assertSame(TwoFactorFailure::State, TwoFactorFailed::alreadyConfirmed()->failure);
        self::assertSame(TwoFactorFailure::Policy, TwoFactorFailed::requiredByRole()->failure);
    }

    private function enrolling(): TwoFactor
    {
        return TwoFactor::startEnrolment(
            TwoFactorId::generate(),
            UserId::generate(),
            SealedSecret::fromString('sealed'),
        );
    }

    /**
     * @param list<RecoveryCode>|null $codes
     */
    private function confirmed(?array $codes = null): TwoFactor
    {
        $twoFactor = $this->enrolling();
        $twoFactor->confirm(self::STEP, self::STEP, $codes ?? $this->ten(), new DateTimeImmutable(self::AT));

        return $twoFactor;
    }

    /**
     * @return list<RecoveryCode>
     */
    private function ten(): array
    {
        $codes = [];
        for ($i = 0; $i < RecoveryCodes::COUNT; ++$i) {
            $codes[] = RecoveryCode::generate();
        }

        return $codes;
    }
}
