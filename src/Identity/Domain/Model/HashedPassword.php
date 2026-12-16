<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * A password that has already been through a hasher.
 *
 * It exists so that a plaintext string cannot be assigned where a hash is
 * expected. That mistake is invisible at a glance, survives code review, and
 * stores passwords in clear — a type is a cheap way to make it impossible.
 *
 * The domain never hashes anything itself: hashing is an infrastructure concern
 * with a cost parameter and an upgrade path, behind the PasswordHasher port.
 */
final readonly class HashedPassword implements Stringable
{
    private function __construct(public string $value)
    {
    }

    public static function fromHash(string $hash): self
    {
        if ('' === trim($hash)) {
            throw new InvalidArgumentException('A password hash must not be empty.');
        }

        return new self($hash);
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
