<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Repository\LotRepository;

final readonly class ListLotsAwaitingReviewHandler
{
    public function __construct(private LotRepository $lots) {}

    /**
     * @return list<Lot>
     */
    public function __invoke(ListLotsAwaitingReview $query): array
    {
        return $this->lots->findAwaitingReview();
    }
}
