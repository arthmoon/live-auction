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

final readonly class ConfirmTwoFactorEnrolmentHandler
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
    public function __invoke(ConfirmTwoFactorEnrolment $command): array
    {
        $twoFactor = $this->twoFactors->findForUser(UserId::fromString($command->userId))
            ?? throw TwoFactorFailed::notEnrolled();

        $now = $this->clock->now();
        $currentStep = intdiv($now->getTimestamp(), TwoFactor::STEP_SECONDS);

        $codes = [];
        for ($i = 0; $i < RecoveryCodes::COUNT; ++$i) {
            $codes[] = RecoveryCode::generate();
        }

        // Saved either way: a wrong code leaves a failure on the counter, and a
        // throttle that forgets its failures when the request fails is not a
        // throttle. The codes above are thrown away unread if confirm() refuses.
        try {
            $twoFactor->confirm($this->matchingStep($twoFactor, $command->code, $currentStep), $currentStep, $codes, $now);
        } finally {
            $this->twoFactors->save($twoFactor);
        }

        return $codes;
    }

    private function matchingStep(TwoFactor $twoFactor, string $code, int $currentStep): ?int
    {
        if ('' === $code) {
            return null;
        }

        return $this->secrets->matchingStep($twoFactor->secret(), $code, $currentStep, TwoFactor::WINDOW);
    }
}
