<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Model\HashedPassword;

/**
 * Hashing is infrastructure: it has a cost parameter, an algorithm that will be
 * superseded, and a migration path. The domain only ever holds the result.
 */
interface PasswordHasher
{
    public function hash(string $plainPassword): HashedPassword;

    public function verify(HashedPassword $hash, string $plainPassword): bool;

    /**
     * True when the stored hash was produced with parameters we no longer use.
     * Checked at sign-in, because that is the only moment the plaintext is
     * available to rehash with.
     */
    public function needsRehash(HashedPassword $hash): bool;
}
