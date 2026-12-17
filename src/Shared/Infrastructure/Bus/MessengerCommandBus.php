<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Bus;

use App\Shared\Application\Port\CommandBus;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Where a dispatched command actually goes is decided in messenger.yaml, not
 * here — which is the point of the port: routing is configuration, and
 * configuration is not a thing a use case should be able to read.
 */
final readonly class MessengerCommandBus implements CommandBus
{
    public function __construct(private MessageBusInterface $commandBus) {}

    public function dispatch(object $command): void
    {
        $this->commandBus->dispatch($command);
    }
}
