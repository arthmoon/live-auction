<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Bus;

use App\Shared\Domain\Clock\FrozenClock;
use App\Shared\Infrastructure\Bus\MessengerCommandBus;
use App\Tests\Support\Shared\RecordingMessageBus;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * "Not before" is a promise, and the transport underneath rounds down twice.
 *
 * Found by running a real auction, not by reasoning: the unit tests had a
 * fake bus that recorded the moment it was given, and a fake cannot round.
 */
#[CoversClass(MessengerCommandBus::class)]
final class MessengerCommandBusTest extends TestCase
{
    private const string NOW = '2026-12-18T12:00:00.000000+00:00';

    private RecordingMessageBus $messenger;

    private MessengerCommandBus $bus;

    protected function setUp(): void
    {
        $this->messenger = new RecordingMessageBus();
        $this->bus = new MessengerCommandBus($this->messenger, new FrozenClock(self::NOW));
    }

    /**
     * Always a whole number of seconds, never fewer than asked for, and one
     * to spare for the column that drops the fraction.
     */
    #[DataProvider('moments')]
    public function testADelayIsRoundedUpToAWholeSecondAndGivenOneMore(string $at, int $expectedMilliseconds): void
    {
        $this->bus->dispatchAt(new stdClass(), new DateTimeImmutable($at));

        self::assertCount(1, $this->messenger->dispatched);
        $delay = $this->messenger->dispatched[0]->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delay);
        self::assertSame($expectedMilliseconds, $delay->getDelay());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function moments(): iterable
    {
        yield 'a whole number of seconds away' => ['2026-12-18T12:00:45.000000+00:00', 46_000];
        yield 'a little over' => ['2026-12-18T12:00:44.200000+00:00', 46_000];
        yield 'a hair over a second boundary' => ['2026-12-18T12:00:45.001000+00:00', 47_000];
        yield 'a millisecond from now' => ['2026-12-18T12:00:00.001000+00:00', 2_000];
        yield 'an hour' => ['2026-12-18T13:00:00.000000+00:00', 3_601_000];
    }

    /**
     * Any moment is "not before" a moment that has already gone. No delay,
     * and no padding either: there is nothing left to be early for.
     */
    #[DataProvider('momentsAlreadyGone')]
    public function testAMomentThatHasPassedMeansNow(string $at): void
    {
        $this->bus->dispatchAt(new stdClass(), new DateTimeImmutable($at));

        self::assertCount(1, $this->messenger->dispatched);
        self::assertNull($this->messenger->dispatched[0]->last(DelayStamp::class));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function momentsAlreadyGone(): iterable
    {
        yield 'this very instant' => [self::NOW];
        yield 'a second ago' => ['2026-12-18T11:59:59.000000+00:00'];
        yield 'yesterday' => ['2026-12-17T12:00:00.000000+00:00'];
    }

    public function testAnOrdinaryDispatchCarriesNoDelay(): void
    {
        $this->bus->dispatch(new stdClass());

        self::assertCount(1, $this->messenger->dispatched);
        self::assertNull($this->messenger->dispatched[0]->last(DelayStamp::class));
    }
}
