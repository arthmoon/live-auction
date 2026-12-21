<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Outbox;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The process that keeps the outbox moving.
 *
 * It polls, and the idle pause is the floor under how late an event can be.
 * That is acceptable while nothing is watching in real time; before bids
 * reach a browser it has to become a wake-up (LISTEN/NOTIFY) rather than a
 * nap, and the pause below then turns into the safety net instead of the
 * mechanism.
 *
 * A failure is not caught here. The pass rolled back, nothing was marked, and
 * whatever supervises this process restarts it into a clean state — which is
 * a better recovery than anything a loop could improvise around a closed
 * entity manager.
 */
#[AsCommand(name: 'app:outbox:relay', description: 'Publish what the outbox holds, oldest first.')]
final class RelayOutboxCommand extends Command implements SignalableCommandInterface
{
    private bool $stopping = false;

    /**
     * The resetter is what `messenger:consume` uses between messages, and it
     * is here for the same reason. A console process that runs for hours
     * keeps whatever services accumulate — in development, Doctrine's
     * profiler holds on to every query with its backtrace. The first version
     * of this command did not reset, grew by about ten megabytes a minute,
     * hit the memory limit roughly every fifty minutes and was restarted, for
     * three days, without anyone noticing: a crash that the supervisor
     * quietly undoes looks exactly like a process that works.
     */
    public function __construct(
        private readonly OutboxRelay $relay,
        #[Autowire(service: 'services_resetter')]
        private readonly ResetInterface $resetter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Make one pass and exit.')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Events per pass.', '100')
            ->addOption('idle-ms', null, InputOption::VALUE_REQUIRED, 'Pause when there was nothing to send.', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $batch = max(1, $this->number($input, 'batch'));
        $idleMicroseconds = max(0, $this->number($input, 'idle-ms')) * 1000;
        $once = true === $input->getOption('once');

        do {
            $sent = $this->relay->relay($batch);

            // After every pass, idle ones included: an idle pass still runs
            // its queries, and in a loop that is ten passes a second.
            $this->resetter->reset();

            if ($sent > 0) {
                $output->writeln(\sprintf('relayed %d', $sent), OutputInterface::VERBOSITY_VERBOSE);
            }

            if ($once) {
                break;
            }

            // Only when the last pass found nothing. A full batch means there
            // is probably more, and sleeping between batches of a backlog is
            // how a backlog stays one.
            if (0 === $sent) {
                usleep($idleMicroseconds);
            }
        } while (!$this->stopping);

        return Command::SUCCESS;
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return [\SIGTERM, \SIGINT];
    }

    /**
     * Finish the pass in hand, then leave. A pass is one transaction, so
     * there is never a half-relayed batch to clean up after.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopping = true;

        return false;
    }

    private function number(InputInterface $input, string $option): int
    {
        $value = $input->getOption($option);

        return is_numeric($value) ? (int) $value : 0;
    }
}
