<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Repository\LotRepository;
use Psr\Clock\ClockInterface;

/**
 * No ownership check: a curator is not the owner, and that is the point of the
 * role. Who may dispatch this is decided at the edge, by the firewall.
 */
final readonly class ApproveLotHandler
{
    public function __construct(
        private LotRepository $lots,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws LotNotFound
     * @throws LotRejected
     */
    public function __invoke(ApproveLot $command): void
    {
        $lot = $this->lots->get(LotId::fromString($command->lotId));

        $lot->approve($this->clock->now());

        $this->lots->save($lot);
    }
}
