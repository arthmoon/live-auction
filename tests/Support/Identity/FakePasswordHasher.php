<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\PlainPassword;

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
final readonly class FakePasswordHasher implements PasswordHasher
{
    public function __construct(private bool $stale = false) {}

    public function hash(PlainPassword $plainPassword): HashedPassword
    {
        return $this->digest($plainPassword->value);
    }

    /**
     * Goes through digest() rather than hash(): a candidate at sign-in is a
     * bare string that need not satisfy today's rules, so building a
     * PlainPassword out of it here would reject old passwords instead of
     * failing to match them.
     */
    public function verify(HashedPassword $hash, string $plainPassword): bool
    {
        return $hash->equals($this->digest($plainPassword));
    }

    private function digest(string $plainPassword): HashedPassword
    {
        return HashedPassword::fromHash('fake:' . hash('sha256', $plainPassword));
    }

    public function needsRehash(HashedPassword $hash): bool
    {
        return $this->stale;
    }
}
