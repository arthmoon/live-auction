<?php

declare(strict_types=1);

namespace App\Tests\Support\Catalog;

use App\Shared\Application\Port\CommandBus;
use DateTimeImmutable;

/**
 * A bus that only remembers. The handler under test is the one that decides
 * whether a message should be sent at all; where it goes afterwards is
 * configured, not coded.
 */
final class CollectingBus implements CommandBus
{
    /** @var list<object> */
    public array $dispatched = [];

    /** @var list<array{command: object, at: DateTimeImmutable}> */
    public array $scheduled = [];

    public function dispatch(object $command): void
    {
        $this->dispatched[] = $command;
    }

    public function dispatchAt(object $command, DateTimeImmutable $at): void
    {
        $this->scheduled[] = ['command' => $command, 'at' => $at];
    }
}
