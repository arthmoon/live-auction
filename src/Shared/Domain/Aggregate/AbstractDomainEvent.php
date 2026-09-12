<?php

declare(strict_types=1);

namespace App\Shared\Domain\Aggregate;

use DateTimeImmutable;
use Symfony\Component\Uid\Uuid;

/**
 * Boilerplate every concrete event needs: its own id and the moment it happened.
 *
 * occurredAt is passed in, never read from the system clock, so an aggregate
 * standing at an arbitrary point in time produces events stamped with that time.
 * That is what makes soft-close behaviour testable without sleeping.
 */
abstract readonly class AbstractDomainEvent implements DomainEvent
{
    public string $eventId;

    public function __construct(
        public DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        $this->eventId = $eventId ?? Uuid::v7()->toRfc4122();
    }

    final public function eventId(): string
    {
        return $this->eventId;
    }

    final public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
