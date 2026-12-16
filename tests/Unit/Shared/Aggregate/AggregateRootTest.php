<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Aggregate;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use App\Shared\Domain\Aggregate\AggregateRoot;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

final readonly class SomethingHappened extends AbstractDomainEvent
{
    public function __construct(
        private string $aggregateId,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'test.something_happened';
    }

    public function aggregateId(): string
    {
        return $this->aggregateId;
    }

    public function payload(): array
    {
        return ['aggregateId' => $this->aggregateId];
    }
}

final class TestAggregate extends AggregateRoot
{
    public function doSomething(DateTimeImmutable $at): void
    {
        $this->recordThat(new SomethingHappened('agg-1', $at));
    }
}

#[CoversClass(AggregateRoot::class)]
#[CoversClass(AbstractDomainEvent::class)]
final class AggregateRootTest extends TestCase
{
    public function testEventsAreRecordedNotPublished(): void
    {
        $aggregate = new TestAggregate();
        self::assertFalse($aggregate->hasRecordedEvents());

        $aggregate->doSomething(new DateTimeImmutable('2026-09-12T10:00:00+00:00'));

        self::assertTrue($aggregate->hasRecordedEvents());
    }

    /**
     * Releasing drains. If it did not, the outbox middleware would write the
     * same event twice on a second flush within one request.
     */
    public function testReleasingDrainsTheBuffer(): void
    {
        $aggregate = new TestAggregate();
        $aggregate->doSomething(new DateTimeImmutable('2026-09-12T10:00:00+00:00'));

        $events = $aggregate->releaseEvents();

        self::assertCount(1, $events);
        self::assertSame([], $aggregate->releaseEvents());
        self::assertFalse($aggregate->hasRecordedEvents());
    }

    public function testEventsCarryTheDomainTimeNotTheWallClock(): void
    {
        $at = new DateTimeImmutable('2020-01-01T00:00:00+00:00');

        $aggregate = new TestAggregate();
        $aggregate->doSomething($at);
        $events = $aggregate->releaseEvents();

        self::assertCount(1, $events);
        $event = $events[0];

        self::assertSame(
            $at->format(DATE_RFC3339_EXTENDED),
            $event->occurredAt()->format(DATE_RFC3339_EXTENDED),
        );
    }

    /**
     * The eventId argument exists so an event can be rebuilt from the
     * domain_events journal carrying the id it was first written with. Lose it
     * on the way back and every consumer's dedupe key changes, which turns
     * at-least-once delivery into at-least-twice processing.
     *
     * Infection found this untested: swapping the operands of the ?? in
     * AbstractDomainEvent left every test passing.
     */
    public function testAnExplicitEventIdSurvivesReconstruction(): void
    {
        $original = new SomethingHappened('agg-1', new DateTimeImmutable('2026-09-12T10:00:00+00:00'));

        $rebuilt = new SomethingHappened(
            $original->aggregateId(),
            $original->occurredAt(),
            $original->eventId(),
        );

        self::assertSame($original->eventId(), $rebuilt->eventId());
    }

    public function testEventsWithoutAnExplicitIdGetTheirOwn(): void
    {
        $at = new DateTimeImmutable('2026-09-12T10:00:00+00:00');

        $first = new SomethingHappened('agg-1', $at);
        $second = new SomethingHappened('agg-1', $at);

        self::assertNotSame($first->eventId(), $second->eventId());
    }

    public function testEventsHaveStableNamesAndUniqueIds(): void
    {
        $at = new DateTimeImmutable('2026-09-12T10:00:00+00:00');

        $aggregate = new TestAggregate();
        $aggregate->doSomething($at);
        $aggregate->doSomething($at);
        $events = $aggregate->releaseEvents();

        self::assertCount(2, $events);
        $first = $events[0];
        $second = $events[1];

        self::assertSame('test.something_happened', $first::eventName());
        self::assertSame(1, $first::schemaVersion());
        self::assertNotSame($first->eventId(), $second->eventId());
    }
}
