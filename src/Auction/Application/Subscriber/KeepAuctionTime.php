<?php

declare(strict_types=1);

namespace App\Auction\Application\Subscriber;

use App\Auction\Application\Command\CloseAuction;
use App\Auction\Application\Command\StartAuction;
use App\Shared\Application\Port\CommandBus;
use App\Shared\Contract\Auction\AuctionEvents;
use App\Shared\Contract\IntegrationEvent;
use DateMalformedStringException;
use DateTimeImmutable;
use UnexpectedValueException;

/**
 * Sets the alarm clock for every auction, and resets it when the end moves.
 *
 * It listens to Auction's own events, through the same door any other
 * context would use. That is not ceremony. The events come out of the outbox,
 * so they are delivered for certain; an alarm set from here is an alarm that
 * cannot be forgotten, whereas one set by the handler that scheduled the
 * auction could be lost to a crash between two lines.
 *
 * Soft-close needs no code of its own. An extension is an event with a new
 * end in it, and a new end gets a new alarm. The old alarm still rings, at
 * an end that is no longer the end, and the aggregate ignores it.
 *
 * Delivered twice, this sets the same alarms twice. Both commands are safe to
 * repeat, so that costs a wasted message and nothing else.
 */
final readonly class KeepAuctionTime
{
    public function __construct(private CommandBus $commands) {}

    public function __invoke(IntegrationEvent $event): void
    {
        if (AuctionEvents::SCHEDULED === $event->name) {
            $this->commands->dispatchAt(new StartAuction($event->aggregateId), $this->moment($event, 'startsAt'));
            $this->commands->dispatchAt(new CloseAuction($event->aggregateId), $this->moment($event, 'endsAt'));

            return;
        }

        if (AuctionEvents::EXTENDED === $event->name) {
            $this->commands->dispatchAt(new CloseAuction($event->aggregateId), $this->moment($event, 'endsAt'));
        }
    }

    /**
     * A known event with an unreadable time is a broken contract, and is
     * thrown rather than skipped: skipping would leave an auction with no
     * alarm and no trace of why.
     */
    private function moment(IntegrationEvent $event, string $field): DateTimeImmutable
    {
        $value = $event->payload[$field] ?? null;

        if (!\is_string($value)) {
            throw new UnexpectedValueException(\sprintf('%s arrived without %s.', $event->name, $field));
        }

        try {
            return new DateTimeImmutable($value);
        } catch (DateMalformedStringException $e) {
            throw new UnexpectedValueException(\sprintf('%s arrived with an unreadable %s.', $event->name, $field), previous: $e);
        }
    }
}
