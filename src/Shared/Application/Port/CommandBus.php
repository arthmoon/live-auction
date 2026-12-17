<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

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
}
