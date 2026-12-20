<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

use App\Auction\Domain\Repository\AuctionRepository;
use App\Shared\Application\Port\CommandBus;
use DateInterval;
use Psr\Clock\ClockInterface;

/**
 * The safety net under the alarm clock.
 *
 * An alarm is a message, and a message can be lost: a worker that failed it
 * until the retries ran out, a queue somebody emptied by hand, a bug nobody
 * has met yet. An auction whose alarm is gone would otherwise stay scheduled,
 * or live, for ever — the one outcome an auction house cannot have.
 *
 * So, every few seconds: whatever should have opened or closed a while ago
 * and has not is sent the very same command the alarm would have sent. Not a
 * second implementation of opening and closing — the same one, asked again.
 * Both commands are safe to repeat, which is the only reason this can be so
 * blunt: if the alarm does turn up after all, the second arrival changes
 * nothing.
 *
 * Polling was rejected as the way to run auctions (ADR 0017) and is kept as
 * exactly this, the thing that catches what the real mechanism dropped.
 */
final readonly class SweepOverdueAuctionsHandler
{
    /**
     * How overdue before the net takes over. Long enough that in ordinary
     * running the alarm always gets there first — it is a couple of seconds
     * late by design — and short enough that a lost alarm costs seconds, not
     * an evening.
     */
    public const int GRACE_SECONDS = 10;

    /** A bound on one pass, so that a backlog is worked off in slices. */
    public const int BATCH = 100;

    public function __construct(
        private AuctionRepository $auctions,
        private CommandBus $commands,
        private ClockInterface $clock,
    ) {}

    public function __invoke(SweepOverdueAuctions $command): void
    {
        $overdueSince = $this->clock->now()->sub(new DateInterval(\sprintf('PT%dS', self::GRACE_SECONDS)));

        // Open before close, for the auction that missed both: it then
        // records that it ran, however briefly, rather than going from
        // scheduled straight to closed.
        foreach ($this->auctions->overdueToStart($overdueSince, self::BATCH) as $auction) {
            $this->commands->dispatch(new StartAuction($auction->id()->value));
        }

        foreach ($this->auctions->overdueToClose($overdueSince, self::BATCH) as $auction) {
            $this->commands->dispatch(new CloseAuction($auction->id()->value));
        }
    }
}
