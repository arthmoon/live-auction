<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Domain\Model\EmailVerification;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\EmailVerificationRepository;
use DateTimeImmutable;

final class InMemoryEmailVerificationRepository implements EmailVerificationRepository
{
    /** @var array<string, EmailVerification> */
    private array $verifications = [];

    public function save(EmailVerification $verification): void
    {
        $this->verifications[$verification->id()->value] = $verification;
    }

    public function findByTokenHash(TokenHash $hash): ?EmailVerification
    {
        foreach ($this->verifications as $verification) {
            if ($verification->tokenHash()->equals($hash)) {
                return $verification;
            }
        }

        return null;
    }

    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void
    {
        foreach ($this->verifications as $verification) {
            if (!$verification->userId()->equals($userId) || $verification->isConsumed()) {
                continue;
            }

            if ($verification->hasExpiredAt($at)) {
                continue;
            }

            $verification->consume($at);
        }
    }

    public function count(): int
    {
        return \count($this->verifications);
    }

    /**
     * @return list<EmailVerification>
     */
    public function all(): array
    {
        return array_values($this->verifications);
    }
}
