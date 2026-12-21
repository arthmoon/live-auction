<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The two questions the sweeper asks, put to Postgres rather than to an
 * array. The handler is tested against a fake repository that filters in
 * PHP; whether the real one filters the same way is a separate fact.
 */
final class OverdueAuctionsTest extends KernelTestCase
{
    private const string NOW = '2026-12-18T15:00:00+00:00';

    public function testWhatShouldHaveOpenedIsFoundOldestFirst(): void
    {
        self::bootKernel();
        $later = $this->scheduled('2026-12-18T14:00:00+00:00', '2026-12-18T16:00:00+00:00');
        $earlier = $this->scheduled('2026-12-18T13:00:00+00:00', '2026-12-18T16:00:00+00:00');
        $this->scheduled('2026-12-18T15:00:01+00:00', '2026-12-18T16:00:00+00:00');
        $this->live('2026-12-18T12:00:00+00:00', '2026-12-18T16:00:00+00:00');

        $found = $this->auctions()->overdueToStart(new DateTimeImmutable(self::NOW), 10);

        self::assertSame(
            [$earlier->value, $later->value],
            array_map(static fn(Auction $auction): string => $auction->id()->value, $found),
            'Not the one still in the future, and not the one already open.',
        );
    }

    public function testAnAuctionDueAtExactlyTheGivenMomentCounts(): void
    {
        self::bootKernel();
        $id = $this->scheduled(self::NOW, '2026-12-18T16:00:00+00:00');

        $found = $this->auctions()->overdueToStart(new DateTimeImmutable(self::NOW), 10);

        self::assertCount(1, $found);
        self::assertSame($id->value, $found[0]->id()->value);
    }

    /**
     * Whether it ever opened or not: an auction nobody started still has to
     * end, or it stays on the calendar for ever.
     */
    public function testWhatShouldHaveClosedIsFoundWhetherItEverOpenedOrNot(): void
    {
        self::bootKernel();
        $live = $this->live('2026-12-18T12:00:00+00:00', '2026-12-18T14:00:00+00:00');
        $neverOpened = $this->scheduled('2026-12-18T12:00:00+00:00', '2026-12-18T13:00:00+00:00');
        $this->live('2026-12-18T12:00:00+00:00', '2026-12-18T15:00:01+00:00');
        $this->closed('2026-12-18T10:00:00+00:00', '2026-12-18T11:00:00+00:00');

        $found = $this->auctions()->overdueToClose(new DateTimeImmutable(self::NOW), 10);

        self::assertSame(
            [$neverOpened->value, $live->value],
            array_map(static fn(Auction $auction): string => $auction->id()->value, $found),
            'Oldest end first; not the one still running, and not the one already closed.',
        );
    }

    public function testBothQuestionsStopAtTheLimit(): void
    {
        self::bootKernel();
        $this->scheduled('2026-12-18T12:00:00+00:00', '2026-12-18T13:00:00+00:00');
        $this->scheduled('2026-12-18T12:10:00+00:00', '2026-12-18T13:10:00+00:00');
        $this->scheduled('2026-12-18T12:20:00+00:00', '2026-12-18T13:20:00+00:00');

        self::assertCount(2, $this->auctions()->overdueToStart(new DateTimeImmutable(self::NOW), 2));
        self::assertCount(2, $this->auctions()->overdueToClose(new DateTimeImmutable(self::NOW), 2));
    }

    private function scheduled(string $startsAt, string $endsAt): AuctionId
    {
        $auction = $this->anAuction($startsAt, $endsAt);
        $this->auctions()->save($auction);

        return $auction->id();
    }

    private function live(string $startsAt, string $endsAt): AuctionId
    {
        $auction = $this->anAuction($startsAt, $endsAt);
        $auction->start(new DateTimeImmutable($startsAt));
        $this->auctions()->save($auction);

        return $auction->id();
    }

    private function closed(string $startsAt, string $endsAt): AuctionId
    {
        $auction = $this->anAuction($startsAt, $endsAt);
        $auction->start(new DateTimeImmutable($startsAt));
        $auction->close(new DateTimeImmutable($endsAt));
        $this->auctions()->save($auction);

        return $auction->id();
    }

    private function anAuction(string $startsAt, string $endsAt): Auction
    {
        return Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            Terms::any(),
            Terms::increment(),
            Schedule::from(new DateTimeImmutable($startsAt), new DateTimeImmutable($endsAt)),
            null,
            new DateTimeImmutable('2026-12-17T09:00:00+00:00'),
        );
    }

    private function auctions(): AuctionRepository
    {
        $auctions = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $auctions);

        return $auctions;
    }
}
