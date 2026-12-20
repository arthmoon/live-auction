<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use DateTimeImmutable;

/**
 * Work that happens after the caller gets an answer.
 *
 * A use case sometimes decides that something else has to be done, and that
 * decision belongs to the use case. *How* the message travels — which
 * transport, which retry policy, which worker picks it up — does not, and the
 * application layer is not allowed to know it: Messenger is a framework, and
 * the one rule this codebase actually checks is that Application never
 * imports one.
 *
 * The port also marks the seam the transactional outbox will take over. When
 * it lands, the adapter changes and no handler does.
 */
interface CommandBus
{
    public function dispatch(object $command): void;

    /**
     * The same, but not before a given moment.
     *
     * "Not before", and that is all it promises. The command arrives at or
     * after $at, possibly more than once, and whoever handles it has to be
     * safe against both — a late command and a repeated one are the ordinary
     * behaviour of a queue, not its failure.
     */
    public function dispatchAt(object $command, DateTimeImmutable $at): void;
}
