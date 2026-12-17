<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\PasswordResetRepository;
use DateTimeImmutable;

final class InMemoryPasswordResetRepository implements PasswordResetRepository
{
    /** @var array<string, PasswordReset> */
    private array $resets = [];

    public function save(PasswordReset $reset): void
    {
        $this->resets[$reset->id()->value] = $reset;
    }

    public function findByTokenHash(TokenHash $hash): ?PasswordReset
    {
        foreach ($this->resets as $reset) {
            if ($reset->tokenHash()->equals($hash)) {
                return $reset;
            }
        }

        return null;
    }

    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void
    {
        foreach ($this->resets as $reset) {
            if (!$reset->userId()->equals($userId) || $reset->isConsumed()) {
                continue;
            }

            if ($reset->hasExpiredAt($at)) {
                continue;
            }

            $reset->consume($at);
        }
    }

    public function count(): int
    {
        return \count($this->resets);
    }

    /**
     * @return list<PasswordReset>
     */
    public function all(): array
    {
        return array_values($this->resets);
    }
}
