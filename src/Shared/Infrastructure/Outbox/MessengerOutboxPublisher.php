<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Outbox;

use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hands the event to the event bus, which routes it to the async transport.
 *
 * While that transport is Doctrine, this is better than at-least-once: the
 * queue row is written on the same connection, inside the relay's
 * transaction, so "handed on" and "marked as handed on" commit together or
 * not at all. That stops being true the day the DSN points at RabbitMQ — a
 * broker cannot join a database transaction — and from then on a crash
 * between the two means the event is sent again. Which is why subscribers
 * deduplicate on the event id now, while it is still free.
 */
final readonly class MessengerOutboxPublisher implements OutboxPublisher
{
    public function __construct(private MessageBusInterface $eventBus) {}

    public function publish(OutboxMessage $message): void
    {
        $this->eventBus->dispatch($message->toIntegrationEvent());
    }
}
