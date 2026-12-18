<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Outbox;

use App\Shared\Contract\IntegrationEvent;
use App\Shared\Domain\Aggregate\DomainEvent;
use DateTimeImmutable;

/**
 * One domain event, written down in the transaction that caused it.
 *
 * A row here is a promise that the event will be delivered, made at the only
 * moment such a promise can be kept: while the state change it describes is
 * being committed. Dispatching after the commit can lose the event; dispatching
 * before it can announce something that was then rolled back. Writing both in
 * one transaction is the only arrangement in which neither can happen.
 *
 * This is an entity only so that Doctrine carries it in the same flush as the
 * aggregate. Nothing in the domain knows it exists.
 *
 * Not a readonly class, and $seq is not readonly, though no line of PHP here
 * ever reassigns it. Doctrine does: it writes $seq after the insert, by
 * reflection, into an object whose constructor already set it to null.
 * Rector cannot see that and will "fix" it given the chance — rector.php
 * names this file for that reason.
 */
final class OutboxMessage
{
    /**
     * @param array<string, mixed> $payload
     */
    private function __construct(
        private ?int $seq,
        private readonly string $eventId,
        private readonly string $eventName,
        private readonly int $schemaVersion,
        private readonly string $aggregateId,
        private readonly array $payload,
        private readonly DateTimeImmutable $occurredAt,
        private ?DateTimeImmutable $publishedAt,
    ) {}

    public static function from(DomainEvent $event): self
    {
        return new self(
            null,
            $event->eventId(),
            $event::eventName(),
            $event::schemaVersion(),
            $event->aggregateId(),
            $event->payload(),
            $event->occurredAt(),
            null,
        );
    }

    /**
     * The order events were committed in, assigned by the database. Null
     * until the row exists. The relay reads by it, and it is what a consumer
     * can use to notice that it missed something.
     */
    public function seq(): ?int
    {
        return $this->seq;
    }

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function eventName(): string
    {
        return $this->eventName;
    }

    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function aggregateId(): string
    {
        return $this->aggregateId;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function isPublished(): bool
    {
        return $this->publishedAt instanceof DateTimeImmutable;
    }

    /**
     * Called by the relay, inside the transaction that handed the event on.
     * Once, like everything else here: the first moment it went out is the
     * fact worth keeping.
     */
    public function markPublished(DateTimeImmutable $at): void
    {
        $this->publishedAt ??= $at;
    }

    public function toIntegrationEvent(): IntegrationEvent
    {
        return new IntegrationEvent(
            $this->eventId,
            $this->eventName,
            $this->schemaVersion,
            $this->aggregateId,
            $this->payload,
            $this->occurredAt,
        );
    }
}
