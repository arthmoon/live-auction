<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * Condition, provenance, measurements — everything a bidder cannot pick up and
 * turn over.
 *
 * Only the length is checked. What is in it is a curator's judgement, and a
 * rule here that tried to stand in for one would be a rule that rejects an
 * honest description for the shape of its sentences.
 */
final readonly class LotDescription implements Stringable
{
    public const int MIN_LENGTH = 20;

    public const int MAX_LENGTH = 20000;

    private function __construct(public string $value) {}

    public static function fromString(string $value): self
    {
        // Trimmed but not collapsed, unlike a title: paragraphs are meaning
        // here, and squashing them would rewrite what the seller wrote.
        $normalised = trim($value);
        $length = mb_strlen($normalised);

        if ($length < self::MIN_LENGTH) {
            throw new InvalidArgumentException('A lot description must be at least ' . self::MIN_LENGTH . ' characters long.');
        }

        if ($length > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A lot description must be at most ' . self::MAX_LENGTH . ' characters long.');
        }

        return new self($normalised);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
