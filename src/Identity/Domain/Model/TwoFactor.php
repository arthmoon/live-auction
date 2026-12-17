<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\Event\RecoveryCodeUsed;
use App\Identity\Domain\Event\TwoFactorDisabled;
use App\Identity\Domain\Event\TwoFactorEnabled;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Shared\Domain\Aggregate\AggregateRoot;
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

    private function __construct(
        private readonly TwoFactorId $id,
        private readonly UserId $userId,
        private readonly SealedSecret $secret,
        private ?DateTimeImmutable $confirmedAt,
        private ?int $lastAcceptedStep,
        private RecoveryCodes $recoveryCodes,
    ) {}

    /**
     * Enrolment starts unconfirmed on purpose. Between this and confirm() the
     * secret exists and proves nothing: the person has scanned a QR code, which
     * is not evidence that their authenticator produces codes we agree with.
     * Switching it on here would lock out anyone whose scan went wrong.
     */
    public static function startEnrolment(TwoFactorId $id, UserId $userId, SealedSecret $secret): self
    {
        return new self($id, $userId, $secret, null, null, RecoveryCodes::none());
    }

    /**
     * @param list<RecoveryCode> $codes
     *
     * @throws TwoFactorFailed
     */
    public function confirm(int $step, int $currentStep, array $codes, DateTimeImmutable $at): void
    {
        if ($this->isConfirmed()) {
            throw TwoFactorFailed::alreadyConfirmed();
        }

        $this->acceptStep($step, $currentStep);

        $this->confirmedAt = $at;
        $this->recoveryCodes = RecoveryCodes::issue($codes);

        $this->recordThat(new TwoFactorEnabled($this->userId->value, $at));
    }

    /**
     * Takes the step a code was found at, not the code: finding it needs the
     * key, deciding whether to honour it does not.
     *
     * @throws TwoFactorFailed
     */
    public function acceptStep(int $step, int $currentStep): void
    {
        if (abs($step - $currentStep) > self::WINDOW) {
            throw TwoFactorFailed::outsideWindow();
        }

        // Every code up to and including the last accepted one is spent, not
        // just that one code. Authenticators show the same six digits for a
        // whole step, so without this the code on screen stays usable until it
        // rolls over — and a code read over someone's shoulder is good for as
        // long as they can see it.
        if (null !== $this->lastAcceptedStep && $step <= $this->lastAcceptedStep) {
            throw TwoFactorFailed::codeAlreadyUsed();
        }

        $this->lastAcceptedStep = $step;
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

        $hash = $code->hash();

        if (!$this->recoveryCodes->hasUnused($hash)) {
            throw TwoFactorFailed::noSuchRecoveryCode();
        }

        $this->recoveryCodes = $this->recoveryCodes->consume($hash, $at);

        $this->recordThat(new RecoveryCodeUsed(
            $this->userId->value,
            $this->recoveryCodes->remaining(),
            $at,
        ));
    }

    public function isConfirmed(): bool
    {
        return null !== $this->confirmedAt;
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
