<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Outbox;

/**
 * Where an event goes when it leaves the outbox.
 *
 * The relay knows the order and the bookkeeping; it does not know the
 * destination. Today that is the event bus. Centrifugo comes next, and the
 * relay will not change when it does.
 *
 * Throwing is how a publisher says "not delivered". The relay then marks
 * nothing, and the same rows are offered again on the next pass.
 */
interface OutboxPublisher
{
    public function publish(OutboxMessage $message): void;
}
