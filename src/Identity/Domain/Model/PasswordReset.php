<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\Exception\PasswordResetFailed;
use DateInterval;
use DateTimeImmutable;

/**
 * A single-use, time-limited permission to set a new password without knowing
 * the old one.
 *
 * Holds the token's hash, never the token: see OneTimeToken.
 */
final class PasswordReset
{
    /**
     * One hour, where email verification gets twenty-four.
     *
     * The two links look alike and are not alike. A verification link proves
     * someone can read a mailbox; a reset link hands over the account. Anywhere
     * the message outlives the person's control of the inbox — a shared laptop,
     * a forwarded thread, a mailbox restored from backup, an employer-managed
     * account after the employee leaves — the window is the whole exposure, and
     * the only thing that shortens it is this constant.
     */
    public const string LIFETIME = 'PT1H';

    private function __construct(
        private readonly PasswordResetId $id,
        private readonly UserId $userId,
        private readonly TokenHash $tokenHash,
        private readonly DateTimeImmutable $issuedAt,
        private readonly DateTimeImmutable $expiresAt,
        private ?DateTimeImmutable $consumedAt,
    ) {}

    public static function issue(
        PasswordResetId $id,
        UserId $userId,
        OneTimeToken $token,
        DateTimeImmutable $at,
    ): self {
        return new self(
            $id,
            $userId,
            $token->hash(),
            $at,
            $at->add(new DateInterval(self::LIFETIME)),
            null,
        );
    }

    /**
     * Spends the reset. Every failure is the same exception, because the caller
     * must not be able to tell an expired token from an unknown one.
     *
     * Spent is checked before expired on purpose: a replayed link and a stale
     * link must not be distinguishable by which error arrives first either.
     *
     * @throws PasswordResetFailed
     */
    public function consume(DateTimeImmutable $at): void
    {
        if ($this->consumedAt instanceof DateTimeImmutable) {
            throw PasswordResetFailed::alreadyUsed();
        }

        if ($this->hasExpiredAt($at)) {
            throw PasswordResetFailed::expired();
        }

        $this->consumedAt = $at;
    }

    /**
     * Expiry is inclusive of the boundary: a reset whose expiresAt has exactly
     * arrived is spent.
     */
    public function hasExpiredAt(DateTimeImmutable $at): bool
    {
        return $at >= $this->expiresAt;
    }

    public function isConsumed(): bool
    {
        return $this->consumedAt instanceof DateTimeImmutable;
    }

    public function id(): PasswordResetId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function tokenHash(): TokenHash
    {
        return $this->tokenHash;
    }

    public function issuedAt(): DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function consumedAt(): ?DateTimeImmutable
    {
        return $this->consumedAt;
    }
}
