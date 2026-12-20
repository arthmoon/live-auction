<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Bus;

use App\Shared\Application\Port\CommandBus;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Where a dispatched command actually goes is decided in messenger.yaml, not
 * here — which is the point of the port: routing is configuration, and
 * configuration is not a thing a use case should be able to read.
 */
final readonly class MessengerCommandBus implements CommandBus
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private ClockInterface $clock,
    ) {}

    public function dispatch(object $command): void
    {
        $this->commandBus->dispatch($command);
    }

    /**
     * Messenger thinks in delays, the domain in moments. The conversion
     * happens here, against the injected clock, and a moment already past
     * becomes "now" rather than a negative delay.
     *
     * A delay only means something on a transport. A command routed
     * synchronously would run at once, so anything sent through here has to
     * be routed to one — which is stated in messenger.yaml next to the
     * commands it applies to.
     */
    public function dispatchAt(object $command, DateTimeImmutable $at): void
    {
        $now = $this->clock->now();
        $milliseconds = (int) round(((float) $at->format('U.u') - (float) $now->format('U.u')) * 1000);

        $this->commandBus->dispatch($command, [new DelayStamp(max(0, $milliseconds))]);
    }
}
