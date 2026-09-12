<?php

declare(strict_types=1);

namespace App\Shared\Domain\Aggregate;

use DateTimeImmutable;

/**
 * Something that happened in the domain. Past tense, always.
 *
 * These are written to the outbox inside the same transaction as the state
 * change that produced them, then relayed at-least-once. Consumers must
 * therefore be idempotent — dedupe on eventId().
 */
interface DomainEvent
{
    public function eventId(): string;

    public function occurredAt(): DateTimeImmutable;

    /**
     * Stable wire name, e.g. "bidding.bid_accepted". Never the FQCN: class names
     * get refactored, and an event written a year ago must still be readable.
     */
    public static function eventName(): string;

    /**
     * Schema version of the payload. Bump when the shape changes in a way an
     * old consumer cannot read.
     */
    public static function schemaVersion(): int;

    public function aggregateId(): string;

    /**
     * @return array<string, mixed>
     */
    public function payload(): array;
}
