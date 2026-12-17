<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * The category's name in a URL.
 *
 * Globally unique rather than unique among siblings, so that a category keeps
 * its address when it is moved. A path-shaped URL would have to change, and a
 * link printed in a catalogue cannot be asked to change with it.
 */
final readonly class CategorySlug implements Stringable
{
    public const int MAX_LENGTH = 140;

    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        $normalised = strtolower(trim($value));

        if (1 !== preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $normalised)) {
            // No leading, trailing or doubled hyphens, which is what makes
            // "the slug of a name" a function rather than a guess.
            throw new InvalidArgumentException('A slug must be lowercase words joined by single hyphens.');
        }

        if (\strlen($normalised) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A slug must be at most ' . self::MAX_LENGTH . ' characters long.');
        }

        return new self($normalised);
    }

    /**
     * Derives one from a name, for the common case where nobody wants to type
     * it twice. Transliteration is deliberately absent: a name in a script
     * without an obvious Latin form must be given a slug by a person, not
     * guessed by a table, and that shows up here as a refusal rather than as a
     * row called "kategoriya-1".
     */
    public static function fromName(CategoryName $name): self
    {
        // No strtolower here: fromString does it, and doing it twice reads
        // like one of the two is load-bearing.
        $slug = (string) preg_replace('/[^a-z0-9]+/i', '-', $name->value);

        return self::fromString(trim($slug, '-'));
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
