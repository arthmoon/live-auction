<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * An address that has been checked once, at the edge, and can be passed around
 * afterwards without being checked again. That is the whole value of the type:
 * a function taking Email cannot receive "not an address".
 *
 * Normalised to lower case because two spellings of the same mailbox must not
 * become two accounts — the unique index is on this exact string.
 */
final readonly class Email implements Stringable
{
    /**
     * 254, not the 320 of RFC 5321's full address grammar: 254 is the limit on
     * a path in a real SMTP transaction, and it is what PHP's validator
     * enforces. Setting this to 320 made the guard unreachable — anything
     * between 255 and 320 was rejected further down as "not a valid email
     * address", which is true but says nothing useful, and no valid address of
     * 320 characters exists to test the boundary with.
     */
    public const int MAX_LENGTH = 254;

    /**
     * @param non-empty-string $value
     */
    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        $normalised = mb_strtolower(trim($value));

        if ('' === $normalised) {
            throw new InvalidArgumentException('Email must not be empty.');
        }

        if (mb_strlen($normalised) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(\sprintf('Email must not exceed %d characters.', self::MAX_LENGTH));
        }

        if (false === filter_var($normalised, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException(\sprintf('"%s" is not a valid email address.', $value));
        }

        return new self($normalised);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
