<?php

declare(strict_types=1);

namespace App\Shared\Domain\Identity;

use InvalidArgumentException;
use Stringable;
use Symfony\Component\Uid\Uuid;

/**
 * Base for every typed identifier in the domain.
 *
 * UUID v7 rather than v4: it is time-ordered, so bids and events written in
 * sequence land in adjacent index pages instead of scattering a B-tree. At
 * 100 bids/second that difference is measurable.
 *
 * Typed ids exist so that `placeBid(AuctionId, UserId)` cannot be called with
 * the arguments swapped. Two strings can; two types cannot.
 */
abstract readonly class AggregateId implements Stringable
{
    final private function __construct(public string $value)
    {
    }

    public static function generate(): static
    {
        return new static(Uuid::v7()->toRfc4122());
    }

    public static function fromString(string $value): static
    {
        if (!Uuid::isValid($value)) {
            throw new InvalidArgumentException(
                sprintf('"%s" is not a valid %s.', $value, static::class),
            );
        }

        return new static($value);
    }

    public function equals(self $other): bool
    {
        return static::class === $other::class && $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
