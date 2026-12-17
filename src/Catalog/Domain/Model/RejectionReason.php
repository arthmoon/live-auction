<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * Why a curator sent a lot back. Required, because a rejection the seller
 * cannot act on is a rejection that comes back unchanged.
 */
final readonly class RejectionReason implements Stringable
{
    public const int MIN_LENGTH = 10;

    public const int MAX_LENGTH = 2000;

    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        $normalised = trim($value);
        $length = mb_strlen($normalised);

        if ($length < self::MIN_LENGTH) {
            throw new InvalidArgumentException('A rejection reason must be at least ' . self::MIN_LENGTH . ' characters long.');
        }

        if ($length > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A rejection reason must be at most ' . self::MAX_LENGTH . ' characters long.');
        }

        return new self($normalised);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
