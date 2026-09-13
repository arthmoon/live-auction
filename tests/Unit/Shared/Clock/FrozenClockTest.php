<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Clock;

use App\Shared\Domain\Clock\FrozenClock;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FrozenClock::class)]
final class FrozenClockTest extends TestCase
{
    public function testTimeDoesNotMoveOnItsOwn(): void
    {
        $clock = new FrozenClock('2026-09-12T10:00:00+00:00');

        $first = $clock->now();
        usleep(1000);
        $second = $clock->now();

        // Compared as values, not as objects: the rule under test is "the clock
        // does not move", which must hold whether or not now() returns the very
        // same instance.
        self::assertSame(
            $first->format(DATE_RFC3339_EXTENDED),
            $second->format(DATE_RFC3339_EXTENDED),
        );
    }

    public function testItMovesOnlyWhenAsked(): void
    {
        $clock = new FrozenClock('2026-09-12T10:00:00+00:00');

        $clock->advance('30 seconds');

        self::assertSame('2026-09-12T10:00:30+00:00', $clock->now()->format(DATE_RFC3339));
    }

    /**
     * Soft close is "a bid in the last 30 seconds extends the auction".
     * Standing exactly on that boundary must be a test, not a stopwatch.
     */
    public function testItCanStandExactlyOnAnAuctionBoundary(): void
    {
        $endAt = new DateTimeImmutable('2026-09-12T18:00:00+00:00');
        $clock = new FrozenClock($endAt->modify('-30 seconds'));

        self::assertSame(30, $endAt->getTimestamp() - $clock->now()->getTimestamp());

        $clock->advance('29 seconds');
        self::assertTrue($clock->now() < $endAt, 'One second before the hammer, bids are still open.');

        $clock->advance('1 second');
        // advance() builds a new DateTimeImmutable, so identity is the wrong
        // question here — only the instant matters.
        self::assertSame(
            $endAt->getTimestamp(),
            $clock->now()->getTimestamp(),
            'On the hammer, they are not.',
        );
    }

    public function testItCanBeMovedToAnAbsolutePoint(): void
    {
        $clock = new FrozenClock();
        $clock->moveTo('2030-01-01T00:00:00+00:00');

        self::assertSame('2030', $clock->now()->format('Y'));
    }
}
