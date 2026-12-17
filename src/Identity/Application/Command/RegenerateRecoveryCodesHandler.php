<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\TotpSecrets;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Domain\Model\RecoveryCodes;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorRepository;
use Psr\Clock\ClockInterface;

/**
 * Without this, running out of recovery codes and losing the phone is a
 * permanent lockout. With it, a person who has just spent one can replace the
 * whole list — which is also what you want after using one, because a code
 * that has been typed somewhere is a code that has been somewhere.
 */
final readonly class RegenerateRecoveryCodesHandler
{
    public function __construct(
        private TwoFactorRepository $twoFactors,
        private TotpSecrets $secrets,
        private ClockInterface $clock,
    ) {}

    /**
     * @return list<RecoveryCode> shown once and never again
     *
     * @throws TwoFactorFailed
     */
    public function __invoke(RegenerateRecoveryCodes $command): array
    {
        $twoFactor = $this->twoFactors->findForUser(UserId::fromString($command->userId))
            ?? throw TwoFactorFailed::notEnrolled();

        $now = $this->clock->now();
        $currentStep = TwoFactor::stepAt($now);

        // Costs a code, like every other change to the second factor: handing
        // a new list of ten keys to whoever is holding a stolen session is the
        // same thing as handing over the account.
        try {
            $twoFactor->acceptStep(
                '' === $command->code
                    ? null
                    : $this->secrets->matchingStep($twoFactor->secret(), $command->code, $currentStep, TwoFactor::WINDOW),
                $currentStep,
                $now,
            );
        } catch (TwoFactorFailed $failure) {
            $this->twoFactors->save($twoFactor);

            throw $failure;
        }

        $codes = [];
        for ($i = 0; $i < RecoveryCodes::COUNT; ++$i) {
            $codes[] = RecoveryCode::generate();
        }

        $twoFactor->reissueRecoveryCodes($codes);
        $this->twoFactors->save($twoFactor);

        return $codes;
    }
}
