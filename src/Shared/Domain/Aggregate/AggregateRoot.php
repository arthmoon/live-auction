<?php

declare(strict_types=1);

namespace App\Shared\Domain\Aggregate;

/**
 * Aggregates record what happened; they never publish it themselves.
 *
 * Publishing is a transactional concern: the outbox drains these events
 * during the flush that saves the aggregate and writes them alongside the
 * state change, in one commit. An
 * aggregate that dispatched its own events would be an aggregate that can
 * announce a bid that was later rolled back.
 */
abstract class AggregateRoot
{
    /** @var list<DomainEvent> */
    private array $recordedEvents = [];

    final protected function recordThat(DomainEvent $event): void
    {
        $this->recordedEvents[] = $event;
    }

    /**
     * @return list<DomainEvent>
     */
    final public function releaseEvents(): array
    {
        $events = $this->recordedEvents;
        $this->recordedEvents = [];

        return $events;
    }

    final public function hasRecordedEvents(): bool
    {
        return [] !== $this->recordedEvents;
    }
}
