<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorRepository;

final class InMemoryTwoFactorRepository implements TwoFactorRepository
{
    /** @var array<string, TwoFactor> */
    private array $twoFactors = [];

    public function save(TwoFactor $twoFactor): void
    {
        $this->twoFactors[$twoFactor->id()->value] = $twoFactor;
    }

    public function findForUser(UserId $userId): ?TwoFactor
    {
        foreach ($this->twoFactors as $twoFactor) {
            if ($twoFactor->userId()->equals($userId)) {
                return $twoFactor;
            }
        }

        return null;
    }

    public function remove(TwoFactor $twoFactor): void
    {
        unset($this->twoFactors[$twoFactor->id()->value]);
    }

    public function count(): int
    {
        return \count($this->twoFactors);
    }
}
