<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\TotpSecrets;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorRepository;
use App\Identity\Domain\Repository\UserRepository;
use Psr\Clock\ClockInterface;

final readonly class DisableTwoFactorHandler
{
    public function __construct(
        private UserRepository $users,
        private TwoFactorRepository $twoFactors,
        private TotpSecrets $secrets,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws TwoFactorFailed
     */
    public function __invoke(DisableTwoFactor $command): void
    {
        $user = $this->users->get(UserId::fromString($command->userId));

        // Asked before anything else, so that a seller who types the right code
        // still gets told no, and gets told why — this refusal is policy, not
        // a failed check, and hiding it behind "wrong code" would send them
        // looking for a problem with their phone.
        if ($user->role()->requiresSecondFactor()) {
            throw TwoFactorFailed::requiredByRole();
        }

        $twoFactor = $this->twoFactors->findForUser($user->id())
            ?? throw TwoFactorFailed::notEnrolled();

        if (!$twoFactor->isConfirmed()) {
            // Nothing is protecting anything yet, so there is nothing to prove
            // and nothing worth announcing: an abandoned scan is being tidied
            // away, not a protection being removed.
            $this->twoFactors->remove($twoFactor);

            return;
        }

        $now = $this->clock->now();
        $currentStep = intdiv($now->getTimestamp(), TwoFactor::STEP_SECONDS);

        // Switching the second factor off is exactly what someone who has
        // stolen a session wants to do, so it costs a code like everything else
        // — and a wrong one counts towards the lockout like everywhere else.
        $step = '' === $command->code
            ? null
            : $this->secrets->matchingStep($twoFactor->secret(), $command->code, $currentStep, TwoFactor::WINDOW);

        try {
            $twoFactor->acceptStep($step, $currentStep, $now);
        } catch (TwoFactorFailed $failure) {
            $this->twoFactors->save($twoFactor);

            throw $failure;
        }

        $twoFactor->disable($now);

        $this->twoFactors->remove($twoFactor);
    }
}
