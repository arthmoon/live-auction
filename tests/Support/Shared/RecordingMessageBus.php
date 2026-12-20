<?php

declare(strict_types=1);

namespace App\Tests\Support\Shared;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Messenger's own bus, standing still: it keeps each envelope exactly as it
 * was handed over, stamps included, and does nothing with it.
 */
final class RecordingMessageBus implements MessageBusInterface
{
    /** @var list<Envelope> */
    public array $dispatched = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $envelope = Envelope::wrap($message, $stamps);
        $this->dispatched[] = $envelope;

        return $envelope;
    }
}
