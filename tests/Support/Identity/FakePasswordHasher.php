<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\HashedPassword;

/**
 * Deliberately not a hash: domain tests should not spend 100ms per case paying
 * bcrypt's cost factor. The real adapter is covered by its own integration test.
 */
final class FakePasswordHasher implements PasswordHasher
{
    public function __construct(private readonly bool $stale = false)
    {
    }

    public function hash(string $plainPassword): HashedPassword
    {
        return HashedPassword::fromHash('fake:'.$plainPassword);
    }

    public function verify(HashedPassword $hash, string $plainPassword): bool
    {
        return $hash->equals($this->hash($plainPassword));
    }

    public function needsRehash(HashedPassword $hash): bool
    {
        return $this->stale;
    }
}
