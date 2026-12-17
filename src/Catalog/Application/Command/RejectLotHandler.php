<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\RejectionReason;
use App\Catalog\Domain\Repository\LotRepository;
use Psr\Clock\ClockInterface;

final readonly class RejectLotHandler
{
    public function __construct(
        private LotRepository $lots,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws LotNotFound
     * @throws LotRejected
     */
    public function __invoke(RejectLot $command): void
    {
        $lot = $this->lots->get(LotId::fromString($command->lotId));

        $lot->reject(RejectionReason::fromString($command->reason), $this->clock->now());

        $this->lots->save($lot);
    }
}
