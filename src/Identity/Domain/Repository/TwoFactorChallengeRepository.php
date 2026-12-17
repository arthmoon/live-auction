<?php

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\TwoFactorChallenge;
use App\Identity\Domain\Model\UserId;
use DateTimeImmutable;

interface TwoFactorChallengeRepository
{
    public function save(TwoFactorChallenge $challenge): void;

    /**
     * Lookup is by hash because the plaintext challenge is never stored.
     */
    public function findByTokenHash(TokenHash $hash): ?TwoFactorChallenge;

    /**
     * A fresh password step retires the outstanding challenges. Otherwise
     * every sign-in attempt leaves another live one behind, and "one challenge,
     * one attempt" becomes "as many attempts as you have tabs open".
     */
    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void;
}
