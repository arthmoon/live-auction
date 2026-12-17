<?php

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Model\EmailVerification;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\UserId;
use DateTimeImmutable;

interface EmailVerificationRepository
{
    public function save(EmailVerification $verification): void;

    /**
     * Lookup is by hash because the plaintext token is never stored. Returns
     * null for an unknown token; the caller must answer the same way it answers
     * an expired one.
     */
    public function findByTokenHash(TokenHash $hash): ?EmailVerification;

    /**
     * Issuing a new verification must retire the outstanding ones. Otherwise an
     * old message — forwarded, left in a shared inbox, sitting in a backup —
     * stays as good as the new one for as long as it has not expired.
     */
    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void;
}
