<?php

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\UserId;
use DateTimeImmutable;

interface PasswordResetRepository
{
    public function save(PasswordReset $reset): void;

    /**
     * Lookup is by hash because the plaintext token is never stored. Returns
     * null for an unknown token; the caller must answer the same way it answers
     * an expired one.
     */
    public function findByTokenHash(TokenHash $hash): ?PasswordReset;

    /**
     * Called twice in this flow, for two different reasons.
     *
     * Issuing a new link retires the older ones, so that a message sitting in a
     * forwarded thread stops working the moment the person asks again. And a
     * completed reset retires every other outstanding link, because once the
     * password has changed, a second link in the same mailbox is a second
     * chance for whoever else can read it.
     */
    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void;
}
