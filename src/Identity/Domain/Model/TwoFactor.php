<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\Event\RecoveryCodeUsed;
use App\Identity\Domain\Event\TwoFactorDisabled;
use App\Identity\Domain\Event\TwoFactorEnabled;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Shared\Domain\Aggregate\AggregateRoot;
use DateInterval;
use DateTimeImmutable;

/**
 * One account's second factor: a sealed TOTP secret, the policy for accepting
 * codes from it, and the recovery codes that stand in for a lost phone.
 *
 * It computes no codes. Turning a secret and a moment into six digits needs the
 * key that unseals the secret, and that key belongs to infrastructure. What
 * lives here is everything that is a decision rather than an algorithm: how far
 * the clocks may drift, that a code works once, and when the whole thing counts
 * as switched on.
 */
final class TwoFactor extends AggregateRoot
{
    /** RFC 6238's default, and what every authenticator app assumes. */
    public const int STEP_SECONDS = 30;

    public const int DIGITS = 6;

    /**
     * One step either side, so a phone whose clock is up to thirty seconds out
     * still works. Wider is tempting and costs real security: each extra step
     * is another live code at any instant, and a code captured in transit stays
     * usable for that much longer.
     */
    public const int WINDOW = 1;

    /**
     * Six digits is a million codes and the window keeps three of them alive,
     * so an attacker who already has the password needs roughly three hundred
     * thousand guesses for even odds. Five in a row costs a quarter of an hour.
     *
     * Counted here rather than in a rate limiter in front of the endpoint,
     * because the thing being protected is this account's second factor, not
     * an IP address — and because a rule in the domain can be tested without
     * standing up HTTP.
     */
    public const int MAX_FAILURES = 5;

    public const string LOCKOUT = 'PT15M';

    private function __construct(
        private readonly TwoFactorId $id,
        private readonly UserId $userId,
        private readonly SealedSecret $secret,
        private ?DateTimeImmutable $confirmedAt,
        private ?int $lastAcceptedStep,
        private RecoveryCodes $recoveryCodes,
        private int $failedAttempts,
        private ?DateTimeImmutable $lockedUntil,
    ) {}

    /**
     * Enrolment starts unconfirmed on purpose. Between this and confirm() the
     * secret exists and proves nothing: the person has scanned a QR code, which
     * is not evidence that their authenticator produces codes we agree with.
     * Switching it on here would lock out anyone whose scan went wrong.
     */
    public static function startEnrolment(TwoFactorId $id, UserId $userId, SealedSecret $secret): self
    {
        return new self($id, $userId, $secret, null, null, RecoveryCodes::none(), 0, null);
    }

    /**
     * @param list<RecoveryCode> $codes
     *
     * @throws TwoFactorFailed
     */
    public function confirm(?int $step, int $currentStep, array $codes, DateTimeImmutable $at): void
    {
        if ($this->isConfirmed()) {
            throw TwoFactorFailed::alreadyConfirmed();
        }

        $this->acceptStep($step, $currentStep, $at);

        $this->confirmedAt = $at;
        $this->recoveryCodes = RecoveryCodes::issue($codes);

        $this->recordThat(new TwoFactorEnabled($this->userId->value, $at));
    }

    /**
     * Takes the step a code was found at — or null when it was found at none.
     * Searching needs the key and happens in infrastructure; deciding whether
     * to honour the answer happens here, and so does counting how often the
     * answer was no.
     *
     * Every way of failing goes through one method on purpose. A caller that
     * could reject a code without passing through here would be a caller that
     * forgets to count it.
     *
     * @throws TwoFactorFailed
     */
    public function acceptStep(?int $step, int $currentStep, DateTimeImmutable $at): void
    {
        $this->assertNotLockedAt($at);

        try {
            if (null === $step) {
                throw TwoFactorFailed::badCode();
            }

            if (abs($step - $currentStep) > self::WINDOW) {
                throw TwoFactorFailed::outsideWindow();
            }

            // Every code up to and including the last accepted one is spent,
            // not just that one code. Authenticators show the same six digits
            // for a whole step, so without this the code on screen stays usable
            // until it rolls over — and a code read over someone's shoulder is
            // good for as long as they can see it.
            if (null !== $this->lastAcceptedStep && $step <= $this->lastAcceptedStep) {
                throw TwoFactorFailed::codeAlreadyUsed();
            }
        } catch (TwoFactorFailed $failure) {
            $this->registerFailure($at);

            throw $failure;
        }

        $this->lastAcceptedStep = $step;
        $this->clearFailures();
    }

    /**
     * Announced before the row goes away, because "the second factor was
     * switched off" is the line someone reads after an account is taken over,
     * and a deleted row says nothing at all.
     */
    public function disable(DateTimeImmutable $at): void
    {
        $this->recordThat(new TwoFactorDisabled($this->userId->value, $at));
    }

    /**
     * @throws TwoFactorFailed
     */
    public function useRecoveryCode(RecoveryCode $code, DateTimeImmutable $at): void
    {
        if (!$this->isConfirmed()) {
            throw TwoFactorFailed::notConfirmed();
        }

        $this->assertNotLockedAt($at);

        $hash = $code->hash();

        if (!$this->recoveryCodes->hasUnused($hash)) {
            // Counted like a wrong TOTP code. A recovery code is a credential
            // of the same kind, and an attacker allowed to grind through these
            // unthrottled would simply use this door instead.
            $this->registerFailure($at);

            throw TwoFactorFailed::noSuchRecoveryCode();
        }

        $this->recoveryCodes = $this->recoveryCodes->consume($hash, $at);
        $this->clearFailures();

        $this->recordThat(new RecoveryCodeUsed(
            $this->userId->value,
            $this->recoveryCodes->remaining(),
            $at,
        ));
    }

    /**
     * @param list<RecoveryCode> $codes
     *
     * @throws TwoFactorFailed
     */
    public function reissueRecoveryCodes(array $codes): void
    {
        if (!$this->isConfirmed()) {
            throw TwoFactorFailed::notConfirmed();
        }

        // The old set goes entirely, spent entries included. Half a mailbox of
        // old codes left alive beside a new list is the opposite of what
        // someone asking for a new list wants.
        $this->recoveryCodes = RecoveryCodes::issue($codes);
    }

    /**
     * Which time step a moment falls in. The step size is a rule of ours, so
     * the arithmetic lives next to it rather than being repeated by every
     * handler that needs to ask.
     */
    public static function stepAt(DateTimeImmutable $at): int
    {
        return intdiv($at->getTimestamp(), self::STEP_SECONDS);
    }

    /**
     * Refuses a recovery code that was never ours to begin with — one of the
     * wrong shape, which cannot match anything.
     *
     * It still costs an attempt. Letting a malformed code be free would be a
     * way to tell "wrong shape" from "wrong code" by watching the lockout.
     *
     * @throws TwoFactorFailed
     */
    public function rejectRecoveryCode(DateTimeImmutable $at): never
    {
        $this->assertNotLockedAt($at);
        $this->registerFailure($at);

        throw TwoFactorFailed::noSuchRecoveryCode();
    }

    public function isConfirmed(): bool
    {
        return $this->confirmedAt instanceof DateTimeImmutable;
    }

    public function isLockedAt(DateTimeImmutable $at): bool
    {
        return $this->lockedUntil instanceof DateTimeImmutable && $at < $this->lockedUntil;
    }

    public function failedAttempts(): int
    {
        return $this->failedAttempts;
    }

    public function lockedUntil(): ?DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    /**
     * @throws TwoFactorFailed
     */
    private function assertNotLockedAt(DateTimeImmutable $at): void
    {
        if ($this->isLockedAt($at)) {
            throw TwoFactorFailed::lockedOut();
        }
    }

    private function registerFailure(DateTimeImmutable $at): void
    {
        ++$this->failedAttempts;

        if ($this->failedAttempts < self::MAX_FAILURES) {
            return;
        }

        // The counter resets with the lock rather than carrying over. Otherwise
        // the sixth wrong code after a lock expires locks the account again
        // immediately, and the person who simply mistyped twice in a day is
        // treated like someone grinding through a million codes.
        $this->failedAttempts = 0;
        $this->lockedUntil = $at->add(new DateInterval(self::LOCKOUT));
    }

    private function clearFailures(): void
    {
        $this->failedAttempts = 0;
        $this->lockedUntil = null;
    }

    public function id(): TwoFactorId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function secret(): SealedSecret
    {
        return $this->secret;
    }

    public function confirmedAt(): ?DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function lastAcceptedStep(): ?int
    {
        return $this->lastAcceptedStep;
    }

    public function recoveryCodes(): RecoveryCodes
    {
        return $this->recoveryCodes;
    }
}
