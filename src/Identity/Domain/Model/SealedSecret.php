<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;

/**
 * A TOTP secret as the domain is allowed to see it: sealed, and therefore
 * useless on its own.
 *
 * A TOTP secret is not a password. It cannot be hashed, because both sides have
 * to compute the same code from it — it has to be recoverable, which means it
 * has to be encrypted. A leaked table of plaintext secrets is a leaked table of
 * second factors.
 *
 * So the plaintext never reaches the domain at all. Infrastructure generates it,
 * seals it, and from then on only the adapter that holds the key can turn it
 * back into codes. The aggregate stores an opaque string, which is also what it
 * should be able to reason about: nothing.
 */
final readonly class SealedSecret
{
    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        if ('' === trim($value)) {
            throw new InvalidArgumentException('A sealed secret must not be empty.');
        }

        return new self($value);
    }
}
