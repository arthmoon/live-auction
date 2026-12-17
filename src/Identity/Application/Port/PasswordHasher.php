<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\PlainPassword;
use SensitiveParameter;

/**
 * Hashing is infrastructure: it has a cost parameter, an algorithm that will be
 * superseded, and a migration path. The domain only ever holds the result.
 */
interface PasswordHasher
{
    /**
     * Takes a PlainPassword, so a password that breaks the rules cannot be
     * hashed and stored by a caller that forgot to check.
     */
    public function hash(PlainPassword $plainPassword): HashedPassword;

    /**
     * Takes a bare string, and that asymmetry is deliberate. A candidate at
     * sign-in only has to match what is stored; holding it to today's rules
     * would lock out everyone who chose a password under yesterday's.
     */
    public function verify(HashedPassword $hash, #[SensitiveParameter] string $plainPassword): bool;

    /**
     * True when the stored hash was produced with parameters we no longer use.
     * Checked at sign-in, because that is the only moment the plaintext is
     * available to rehash with.
     */
    public function needsRehash(HashedPassword $hash): bool;
}
