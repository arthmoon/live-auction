<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\TotpSecrets;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorChallengeRepository;
use App\Identity\Domain\Repository\TwoFactorRepository;
use App\Identity\Domain\Repository\UserRepository;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class CompleteTwoFactorChallengeHandler
{
    public function __construct(
        private UserRepository $users,
        private TwoFactorRepository $twoFactors,
        private TwoFactorChallengeRepository $challenges,
        private TotpSecrets $secrets,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws TwoFactorFailed
     */
    public function __invoke(CompleteTwoFactorChallenge $command): UserId
    {
        $now = $this->clock->now();

        $challenge = $this->challenges->findByTokenHash($this->hashOf($command->challenge))
            ?? throw TwoFactorFailed::challengeSpent();

        // Spent first, before anything is checked. Whatever happens next, this
        // challenge is finished: that is what makes the account's five tries
        // five tries rather than five per challenge.
        $challenge->consume($now);
        $this->challenges->save($challenge);

        $twoFactor = $this->twoFactors->findForUser($challenge->userId())
            ?? throw TwoFactorFailed::notEnrolled();

        try {
            if ('' !== $command->recoveryCode) {
                $code = $this->recoveryCode($command->recoveryCode);

                $code instanceof RecoveryCode
                    ? $twoFactor->useRecoveryCode($code, $now)
                    : $twoFactor->rejectRecoveryCode($now);
            } else {
                $step = TwoFactor::stepAt($now);

                $twoFactor->acceptStep(
                    '' === $command->code
                        ? null
                        : $this->secrets->matchingStep($twoFactor->secret(), $command->code, $step, TwoFactor::WINDOW),
                    $step,
                    $now,
                );
            }
        } finally {
            // Saved either way. The failure count is the throttle, and a
            // throttle that forgets its failures when the request fails is not
            // a throttle.
            $this->twoFactors->save($twoFactor);
        }

        $user = $this->users->get($challenge->userId());

        // Suspension can land between the password and the code.
        if (!$user->status()->canAuthenticate()) {
            throw TwoFactorFailed::accountCannotAuthenticate();
        }

        return $user->id();
    }

    /**
     * A challenge that cannot be parsed is a challenge we do not have, and has
     * to come back as the same failure as one that never existed.
     */
    private function hashOf(string $challenge): TokenHash
    {
        try {
            return OneTimeToken::fromString($challenge)->hash();
        } catch (InvalidArgumentException) {
            throw TwoFactorFailed::challengeSpent();
        }
    }

    /**
     * Null for a code of the wrong shape, which the aggregate then refuses and
     * counts like any other wrong code.
     */
    private function recoveryCode(string $value): ?RecoveryCode
    {
        try {
            return RecoveryCode::fromString($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
