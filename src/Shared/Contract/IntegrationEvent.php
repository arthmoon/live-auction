<?php

declare(strict_types=1);

namespace App\Shared\Contract;

use DateTimeImmutable;

/**
 * A domain event as the rest of the system sees it: a name and plain data.
 *
 * Deliberately not the event class. A context that reacted to
 * App\Catalog\Domain\Event\LotApproved would have imported Catalog, and the
 * boundary between the two would be a folder name. What crosses is the wire
 * form — the same thing that sits in the outbox and would cross a network.
 *
 * A subscriber therefore matches on $name and reads $payload defensively,
 * exactly as it would have to if the publisher were another service. That is
 * the point: the day one of these contexts is cut out, nothing about how it
 * listens has to change.
 */
final readonly class IntegrationEvent
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $eventId,
        public string $name,
        public int $schemaVersion,
        public string $aggregateId,
        public array $payload,
        public DateTimeImmutable $occurredAt,
    ) {}
}
