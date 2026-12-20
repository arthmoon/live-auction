<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Scheduler;

use App\Auction\Application\Command\SweepOverdueAuctions;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Runs inside the queue worker, not beside it: `messenger:consume` is given
 * the scheduler's transport along with the real one. No extra process, and
 * the sweeper is alive exactly when something is there to act on what it
 * finds.
 *
 * More than one worker means more than one sweep per interval. That is fine
 * and deliberately not locked against: a sweep only re-sends commands that
 * are safe to repeat.
 */
#[AsSchedule('default')]
final class AuctionSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(
            RecurringMessage::every('10 seconds', new SweepOverdueAuctions()),
        );
    }
}
