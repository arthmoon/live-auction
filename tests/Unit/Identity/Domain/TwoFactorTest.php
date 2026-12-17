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
            $twoFactor->acceptStep(self::STEP + $drift, self::STEP, new DateTimeImmutable(self::AT));

            self::assertSame(self::STEP + $drift, $twoFactor->lastAcceptedStep());
        }
    }

    public function testTwoStepsOfDriftIsRefused(): void
    {
        $twoFactor = $this->enrolling();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('outside the accepted time window');

        $twoFactor->acceptStep(self::STEP + 2, self::STEP, new DateTimeImmutable(self::AT));
    }

    public function testACodeWorksOnlyOnce(): void
    {
        $twoFactor = $this->enrolling();
        $twoFactor->acceptStep(self::STEP, self::STEP, new DateTimeImmutable(self::AT));

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already been accepted');

        $twoFactor->acceptStep(self::STEP, self::STEP, new DateTimeImmutable(self::AT));
    }

    /**
     * Not just the one code: everything up to it. An authenticator shows the
     * same digits for a whole step and the window reaches backwards, so a code
     * read over someone's shoulder would otherwise stay usable.
     */
    public function testEveryStepUpToTheLastAcceptedOneIsSpent(): void
    {
        $twoFactor = $this->enrolling();
        $twoFactor->acceptStep(self::STEP, self::STEP, new DateTimeImmutable(self::AT));

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already been accepted');

        // Still inside the window, and still older than what we have honoured.
        $twoFactor->acceptStep(self::STEP - 1, self::STEP, new DateTimeImmutable(self::AT));
    }

    public function testTheNextStepIsAcceptedAfterOneWasSpent(): void
    {
        $twoFactor = $this->enrolling();
        $twoFactor->acceptStep(self::STEP, self::STEP, new DateTimeImmutable(self::AT));

        $twoFactor->acceptStep(self::STEP + 1, self::STEP + 1, new DateTimeImmutable(self::AT));

        self::assertSame(self::STEP + 1, $twoFactor->lastAcceptedStep());
    }

    public function testAWrongCodeIsRefusedAndCounted(): void
    {
        $twoFactor = $this->confirmed();

        try {
            $twoFactor->acceptStep(null, self::STEP, new DateTimeImmutable(self::AT));
            self::fail('A code that matched no step must be refused.');
        } catch (TwoFactorFailed $e) {
            self::assertSame(TwoFactorFailure::Code, $e->failure);

            // The message, not only the bucket. "No such code" and "outside the
            // window" are the same bucket by design, so a test that checked
            // only the bucket would pass for either — and a missing throw here
            // falls through to the window check, which is a different rule
            // reaching the right answer by accident.
            self::assertSame('The code does not match.', $e->getMessage());
        }

        self::assertSame(1, $twoFactor->failedAttempts());
    }

    /**
     * Every way of being wrong counts, not only "no such code". Otherwise the
     * cheapest path for someone grinding through codes is the one that happens
     * to be counted least.
     */
    public function testEveryKindOfFailureCountsTowardsTheLockout(): void
    {
        $twoFactor = $this->enrolling();
        $at = new DateTimeImmutable(self::AT);

        $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        $this->swallow(fn() => $twoFactor->acceptStep(self::STEP + 9, self::STEP, $at));

        self::assertSame(2, $twoFactor->failedAttempts());
    }

    public function testFiveWrongCodesLockTheAccountForAQuarterOfAnHour(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        self::assertTrue($twoFactor->isLockedAt($at));
        self::assertSame('2026-12-17T09:15:00+00:00', $twoFactor->lockedUntil()?->format(DATE_RFC3339));
    }

    /**
     * Four is not five. A test that only checks the fifth attempt would pass
     * for a rule that locked on the first.
     */
    public function testFourWrongCodesDoNotLockAnything(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES - 1; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        self::assertFalse($twoFactor->isLockedAt($at));
        self::assertSame(TwoFactor::MAX_FAILURES - 1, $twoFactor->failedAttempts());
    }

    public function testTheRightCodeForgetsTheWrongOnes(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));

        $twoFactor->acceptStep(self::STEP + 1, self::STEP + 1, $at);

        self::assertSame(0, $twoFactor->failedAttempts());
    }

    public function testALockedAccountRefusesEvenTheRightCode(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        try {
            $twoFactor->acceptStep(self::STEP + 1, self::STEP + 1, $at);
            self::fail('A locked account must not be opened by the right code either.');
        } catch (TwoFactorFailed $e) {
            self::assertSame(TwoFactorFailure::Throttled, $e->failure);
        }
    }

    public function testTheLockLiftsByItself(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        $after = new DateTimeImmutable('2026-12-17T09:15:00+00:00');
        self::assertFalse($twoFactor->isLockedAt($after), 'The instant the lock names is already free.');

        $twoFactor->acceptStep(self::STEP + 1, self::STEP + 1, $after);

        self::assertSame(self::STEP + 1, $twoFactor->lastAcceptedStep());
    }

    /**
     * The counter resets with the lock. Carrying it over would mean the first
     * wrong code after a lock expires locks the account again immediately.
     */
    public function testTheCounterStartsOverAfterALock(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        self::assertSame(0, $twoFactor->failedAttempts());

        $after = new DateTimeImmutable('2026-12-17T09:20:00+00:00');
        $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $after));

        self::assertFalse($twoFactor->isLockedAt($after));
        self::assertSame(1, $twoFactor->failedAttempts());
    }

    /**
     * A recovery code is a credential of the same kind. Leaving this door
     * unthrottled would simply move the grinding to it.
     */
    public function testAWrongRecoveryCodeCountsToo(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        $this->swallow(fn() => $twoFactor->useRecoveryCode(RecoveryCode::generate(), $at));

        self::assertSame(1, $twoFactor->failedAttempts());
    }

    public function testALockedAccountRefusesRecoveryCodesAsWell(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $twoFactor = $this->confirmed($codes);
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        try {
            $twoFactor->useRecoveryCode($codes[0], $at);
            self::fail('The lock has to cover every way in, or it covers nothing.');
        } catch (TwoFactorFailed $e) {
            self::assertSame(TwoFactorFailure::Throttled, $e->failure);
        }
    }

    public function testANewListOfRecoveryCodesReplacesTheOldOneEntirely(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $twoFactor = $this->confirmed($codes);
        $twoFactor->useRecoveryCode($codes[0], new DateTimeImmutable(self::AT));

        $replacement = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $replacement);
        $twoFactor->reissueRecoveryCodes($replacement);

        // Spent entries go too: half a mailbox of old codes left alive beside a
        // new list is the opposite of what asking for a new list means.
        self::assertSame(10, $twoFactor->recoveryCodes()->total());
        self::assertSame(10, $twoFactor->recoveryCodes()->remaining());
        self::assertFalse($twoFactor->recoveryCodes()->hasUnused($codes[1]->hash()));
        self::assertTrue($twoFactor->recoveryCodes()->hasUnused($replacement[0]->hash()));
    }

    public function testThereAreNoRecoveryCodesToReissueBeforeConfirmation(): void
    {
        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('has not been confirmed');

        $this->enrolling()->reissueRecoveryCodes($this->ten());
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

    public function testAGoodRecoveryCodeForgetsTheWrongCodesToo(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $twoFactor = $this->confirmed($codes);
        $at = new DateTimeImmutable(self::AT);

        $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));

        $twoFactor->useRecoveryCode($codes[0], $at);

        // Getting in is getting in. Leaving the counter standing would lock the
        // account on the next few typos for no reason anyone could explain.
        self::assertSame(0, $twoFactor->failedAttempts());
    }

    /**
     * A recovery code of the wrong shape cannot match anything, and must not be
     * cheaper than one that could: free attempts are a way to tell the two
     * apart by watching when the lockout arrives.
     */
    public function testRefusingAMalformedRecoveryCodeStillCosts(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        try {
            // No self::fail() after this: the method is typed `never`, which
            // says there is no path where it returns.
            $twoFactor->rejectRecoveryCode($at);
        } catch (TwoFactorFailed $e) {
            self::assertSame(TwoFactorFailure::Code, $e->failure);
            self::assertSame('No unused recovery code matches.', $e->getMessage());
        }

        self::assertSame(1, $twoFactor->failedAttempts());
    }

    public function testALockedAccountSaysSoRatherThanRefusingTheShape(): void
    {
        $twoFactor = $this->confirmed();
        $at = new DateTimeImmutable(self::AT);

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $this->swallow(fn() => $twoFactor->acceptStep(null, self::STEP, $at));
        }

        try {
            $twoFactor->rejectRecoveryCode($at);
        } catch (TwoFactorFailed $e) {
            // The lock is checked first, so a locked account does not spend a
            // further attempt on something it was never going to look at.
            self::assertSame(TwoFactorFailure::Throttled, $e->failure);
        }

        self::assertSame(0, $twoFactor->failedAttempts());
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

    /**
     * Runs something that is expected to fail, because these tests are about
     * what the counter did and not about which exception came out.
     *
     * @param callable(): void $attempt
     */
    private function swallow(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('This attempt was supposed to be refused.');
        } catch (TwoFactorFailed) {
            // Counted, which is what the caller asserts.
        }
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
