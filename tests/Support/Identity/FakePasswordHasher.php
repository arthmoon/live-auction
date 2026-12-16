<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\HashedPassword;

/**
 * Deliberately not bcrypt: domain tests should not spend 100ms per case paying
 * its cost factor. The real adapter is covered by its own integration test.
 *
 * It does still hash, though. The first version here returned 'fake:'.$plain,
 * which is not a stand-in for a hasher at all — it is a stand-in for storing
 * the password in clear, and a test asserting the plaintext never reaches
 * storage caught it immediately. A double that cannot fail the way the real
 * thing fails is worse than no double.
 */
final class FakePasswordHasher implements PasswordHasher
{
    public function __construct(private readonly bool $stale = false)
    {
    }

    public function hash(string $plainPassword): HashedPassword
    {
        return HashedPassword::fromHash('fake:'.hash('sha256', $plainPassword));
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
