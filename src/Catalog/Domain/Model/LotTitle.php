<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use InvalidArgumentException;
use Stringable;

final readonly class LotTitle implements Stringable
{
    public const int MIN_LENGTH = 8;

    public const int MAX_LENGTH = 200;

    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        $normalised = trim((string) preg_replace('/\s+/u', ' ', $value));
        $length = mb_strlen($normalised);

        if ($length < self::MIN_LENGTH) {
            // A floor, not a formality: "Vase" is not a lot title, and the
            // catalogue is the only description a remote bidder ever sees.
            throw new InvalidArgumentException('A lot title must be at least ' . self::MIN_LENGTH . ' characters long.');
        }

        if ($length > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A lot title must be at most ' . self::MAX_LENGTH . ' characters long.');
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
