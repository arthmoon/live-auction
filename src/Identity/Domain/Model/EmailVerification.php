<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\Exception\VerificationFailed;
use DateInterval;
use DateTimeImmutable;

/**
 * A single-use, time-limited proof that whoever clicked the link can read the
 * address the account claims.
 *
 * Holds the token's hash, never the token: see OneTimeToken.
 */
final class EmailVerification
{
    /**
     * Long enough to survive a night's sleep and a corporate mail filter, short
     * enough that a forwarded message stops working before it is interesting.
     */
    public const string LIFETIME = 'PT24H';

    private function __construct(
        private readonly EmailVerificationId $id,
        private readonly UserId $userId,
        private readonly TokenHash $tokenHash,
        private readonly DateTimeImmutable $issuedAt,
        private readonly DateTimeImmutable $expiresAt,
        private ?DateTimeImmutable $consumedAt,
    ) {}

    public static function issue(
        EmailVerificationId $id,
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
     * Spends the verification. Every failure is the same exception, because the
     * caller must not be able to tell an expired token from an unknown one.
     *
     * @throws VerificationFailed
     */
    public function consume(DateTimeImmutable $at): void
    {
        if ($this->consumedAt instanceof DateTimeImmutable) {
            throw VerificationFailed::alreadyUsed();
        }

        if ($this->hasExpiredAt($at)) {
            throw VerificationFailed::expired();
        }

        $this->consumedAt = $at;
    }

    /**
     * Expiry is inclusive of the boundary: a verification whose expiresAt has
     * exactly arrived is spent. The alternative gives a token one extra instant
     * of life, which is harmless until it is the instant someone argues about.
     */
    public function hasExpiredAt(DateTimeImmutable $at): bool
    {
        return $at >= $this->expiresAt;
    }

    public function isConsumed(): bool
    {
        return $this->consumedAt instanceof DateTimeImmutable;
    }

    public function id(): EmailVerificationId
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
