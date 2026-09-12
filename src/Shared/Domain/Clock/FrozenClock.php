<?php

declare(strict_types=1);

namespace App\Shared\Domain\Clock;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * A clock that does not move unless told to.
 *
 * Lives in Domain rather than in tests on purpose: "an auction closes at T"
 * is a domain rule, and the ability to stand at an arbitrary T is part of how
 * that rule is expressed. Every time-sensitive test uses this.
 */
final class FrozenClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $now = '2026-01-01T12:00:00+00:00')
    {
        $this->now = $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable($now);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(DateInterval|string $interval): self
    {
        $this->now = $this->now->add(
            $interval instanceof DateInterval ? $interval : DateInterval::createFromDateString($interval),
        );

        return $this;
    }

    public function moveTo(DateTimeImmutable|string $now): self
    {
        $this->now = $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable($now);

        return $this;
    }
}
