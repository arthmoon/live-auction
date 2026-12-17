<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\Exception\TwoFactorFailed;
use DateInterval;
use DateTimeImmutable;

/**
 * What stands between "the password was right" and "here is a token": proof
 * that the password step happened, carried by the person rather than by us.
 *
 * It is not a token. It authenticates nothing, authorises nothing, and the only
 * thing it can be exchanged for is the right to present a second factor. That
 * is why it is an opaque row here instead of a JWT with a "half signed in"
 * claim: a claim like that is one firewall mistake away from being a session,
 * and the mistake would be invisible until someone found it.
 */
final class TwoFactorChallenge
{
    /**
     * Five minutes. Long enough to unlock a phone, find the app and read six
     * digits; short enough that a challenge left in a browser's history or a
     * proxy log is worthless by the time anyone reads it.
     */
    public const string LIFETIME = 'PT5M';

    private function __construct(
        private readonly TwoFactorChallengeId $id,
        private readonly UserId $userId,
        private readonly TokenHash $tokenHash,
        private readonly DateTimeImmutable $issuedAt,
        private readonly DateTimeImmutable $expiresAt,
        private ?DateTimeImmutable $consumedAt,
    ) {}

    public static function issue(
        TwoFactorChallengeId $id,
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
     * Spent before the code is even looked at.
     *
     * One challenge, one attempt. Letting a challenge survive a wrong code
     * would turn the five tries the account allows into five tries per
     * challenge and however many challenges someone cares to ask for — which
     * is the whole throttle, undone by a convenience.
     *
     * @throws TwoFactorFailed
     */
    public function consume(DateTimeImmutable $at): void
    {
        if ($this->consumedAt instanceof DateTimeImmutable) {
            throw TwoFactorFailed::challengeSpent();
        }

        if ($this->hasExpiredAt($at)) {
            throw TwoFactorFailed::challengeSpent();
        }

        $this->consumedAt = $at;
    }

    public function hasExpiredAt(DateTimeImmutable $at): bool
    {
        return $at >= $this->expiresAt;
    }

    public function isConsumed(): bool
    {
        return $this->consumedAt instanceof DateTimeImmutable;
    }

    public function id(): TwoFactorChallengeId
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
