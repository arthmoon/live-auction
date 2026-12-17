<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotRepository;
use Psr\Clock\ClockInterface;

/**
 * Both a seller and a curator withdraw through this. The difference is one
 * field: a seller names themselves and may only touch their own, a curator
 * names nobody and may touch any.
 *
 * Which of the two is calling is settled at the edge. The handler only knows
 * that an empty sellerId means the caller did not claim ownership, and a
 * claimed ownership has to be true.
 */
final readonly class WithdrawLotHandler
{
    public function __construct(
        private LotRepository $lots,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws LotNotFound
     * @throws LotRejected
     */
    public function __invoke(WithdrawLot $command): void
    {
        $id = LotId::fromString($command->lotId);
        $lot = $this->lots->get($id);

        if ('' !== $command->sellerId && !$lot->isOwnedBy(SellerId::fromString($command->sellerId))) {
            throw LotNotFound::withId($id);
        }

        $lot->withdraw($this->clock->now());

        $this->lots->save($lot);
    }
}
