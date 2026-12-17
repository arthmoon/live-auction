<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotRepository;
use Psr\Clock\ClockInterface;

final readonly class SubmitLotForReviewHandler
{
    public function __construct(
        private LotRepository $lots,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws LotNotFound
     * @throws LotRejected
     */
    public function __invoke(SubmitLotForReview $command): void
    {
        $id = LotId::fromString($command->lotId);
        $lot = $this->lots->get($id);

        if (!$lot->isOwnedBy(SellerId::fromString($command->sellerId))) {
            throw LotNotFound::withId($id);
        }

        $lot->submitForReview($this->clock->now());

        $this->lots->save($lot);
    }
}
