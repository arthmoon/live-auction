<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Bus;

use App\Shared\Application\Port\CommandBus;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Where a dispatched command actually goes is decided in messenger.yaml, not
 * here — which is the point of the port: routing is configuration, and
 * configuration is not a thing a use case should be able to read.
 */
final readonly class MessengerCommandBus implements CommandBus
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private ClockInterface $clock,
    ) {}

    public function dispatch(object $command): void
    {
        $this->commandBus->dispatch($command);
    }

    /**
     * Messenger thinks in delays, the domain in moments. The conversion
     * happens here, against the injected clock.
     *
     * "Not before" is the port's promise, and keeping it takes more than
     * subtracting two times. The Doctrine transport counts a delay in whole
     * seconds, rounding down, and then stores the moment in a column with no
     * fractions, rounding down again — so a message asked for at 12:00:00.9
     * can be handed over at 12:00:00.0, almost a second early. Early is not a
     * harmless kind of wrong here: an auction told to close before its end
     * concludes the message is stale and ignores it, and nothing would ever
     * close that auction.
     *
     * So the delay is rounded up to a whole second and given one more. That
     * buys the promise at the price of up to two seconds of lateness, which
     * nothing depends on — whether a bid is in time is decided against the
     * auction's end, never against when the close message happened to run.
     * The padding belongs to this transport and should leave with it.
     *
     * A delay only means something on a transport at all. A command routed
     * synchronously would run at once, so anything sent through here has to
     * be routed to one — stated in messenger.yaml next to the commands.
     */
    public function dispatchAt(object $command, DateTimeImmutable $at): void
    {
        $now = $this->clock->now();

        // In whole microseconds, as integers. A float holds a Unix time with
        // six decimals only just, and "only just" is not what a calculation
        // about rounding should rest on.
        $microseconds = ((int) $at->format('U') - (int) $now->format('U')) * 1_000_000
            + ((int) $at->format('u') - (int) $now->format('u'));

        if ($microseconds <= 0) {
            $this->commandBus->dispatch($command);

            return;
        }

        $seconds = intdiv($microseconds + 999_999, 1_000_000) + 1;

        $this->commandBus->dispatch($command, [new DelayStamp($seconds * 1000)]);
    }
}
