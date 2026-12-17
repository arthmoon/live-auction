<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * What the database holds instead of the token itself.
 *
 * Deterministic on purpose: redeeming a token is a lookup by hash, so an
 * unsalted digest is required — a per-row salt would make finding the row
 * impossible without scanning every one of them.
 */
final readonly class TokenHash implements Stringable
{
    public const int LENGTH = 64;

    private function __construct(public string $value) {}

    public static function of(OneTimeToken $token): self
    {
        return new self(hash('sha256', $token->value));
    }

    public static function fromString(string $value): self
    {
        if (1 !== preg_match('/^[0-9a-f]{' . self::LENGTH . '}$/', $value)) {
            throw new InvalidArgumentException('A token hash must be 64 lowercase hex characters.');
        }

        return new self($value);
    }

    /**
     * Constant-time, because this compares a secret-derived value against one
     * supplied by whoever clicked the link.
     */
    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
