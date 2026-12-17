<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\TwoFactorChallenge;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorChallengeRepository;
use DateTimeImmutable;

final class InMemoryTwoFactorChallengeRepository implements TwoFactorChallengeRepository
{
    /** @var array<string, TwoFactorChallenge> */
    private array $challenges = [];

    public function save(TwoFactorChallenge $challenge): void
    {
        $this->challenges[$challenge->id()->value] = $challenge;
    }

    public function findByTokenHash(TokenHash $hash): ?TwoFactorChallenge
    {
        foreach ($this->challenges as $challenge) {
            if ($challenge->tokenHash()->equals($hash)) {
                return $challenge;
            }
        }

        return null;
    }

    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void
    {
        foreach ($this->challenges as $challenge) {
            if (!$challenge->userId()->equals($userId) || $challenge->isConsumed()) {
                continue;
            }

            if ($challenge->hasExpiredAt($at)) {
                continue;
            }

            $challenge->consume($at);
        }
    }

    public function count(): int
    {
        return \count($this->challenges);
    }
}
