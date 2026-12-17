<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\TwoFactorChallenge;
use App\Identity\Domain\Model\TwoFactorChallengeId;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorChallengeRepository;
use App\Identity\Domain\Repository\TwoFactorRepository;
use Psr\Clock\ClockInterface;

/**
 * Run the moment a password is accepted, and answers the only question the
 * firewall has: is this sign-in finished?
 *
 * Null means yes — no second factor stands in the way, hand over a token. A
 * challenge means no.
 *
 * Answering with null rather than making the caller ask first keeps the rule
 * out of infrastructure. An authentication handler that decided for itself
 * whether 2FA applies would be a second place where "confirmed" is defined.
 */
final readonly class IssueTwoFactorChallengeHandler
{
    public function __construct(
        private TwoFactorRepository $twoFactors,
        private TwoFactorChallengeRepository $challenges,
        private ClockInterface $clock,
    ) {}

    public function __invoke(IssueTwoFactorChallenge $command): ?OneTimeToken
    {
        $userId = UserId::fromString($command->userId);

        $twoFactor = $this->twoFactors->findForUser($userId);

        // An enrolment that was never confirmed protects nothing and must not
        // stand between anyone and their account.
        if (!$twoFactor instanceof TwoFactor || !$twoFactor->isConfirmed()) {
            return null;
        }

        $now = $this->clock->now();

        // Each password step retires the last one's challenge. Otherwise every
        // attempt leaves another live challenge behind, and "one challenge, one
        // attempt" becomes "as many attempts as you have tabs open".
        $this->challenges->consumeOutstandingFor($userId, $now);

        $token = OneTimeToken::generate();

        $this->challenges->save(TwoFactorChallenge::issue(
            TwoFactorChallengeId::generate(),
            $userId,
            $token,
            $now,
        ));

        return $token;
    }
}
