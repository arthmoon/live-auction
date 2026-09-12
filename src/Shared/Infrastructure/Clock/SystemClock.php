<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Clock;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * The only place in the application allowed to ask the operating system what
 * time it is. Always UTC: the server is the authority on time, and an
 * authority with a local timezone is an authority with a bug.
 */
final readonly class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
