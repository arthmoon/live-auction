<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * What the category is called, in the language of the catalogue rather than of
 * the URL. The slug is a separate value for a separate job.
 */
final readonly class CategoryName implements Stringable
{
    public const int MAX_LENGTH = 120;

    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        // Collapsed, not merely trimmed: "Fine  Art" and "Fine Art" are the
        // same name typed twice, and a catalogue that shows both looks broken.
        $normalised = trim((string) preg_replace('/\s+/u', ' ', $value));

        if ('' === $normalised) {
            throw new InvalidArgumentException('A category name must not be empty.');
        }

        if (mb_strlen($normalised) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A category name must be at most ' . self::MAX_LENGTH . ' characters long.');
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
