<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\LotDescription;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotTitle;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\CategoryRepository;
use App\Catalog\Domain\Repository\LotRepository;
use App\Shared\Domain\Money\Money;

final readonly class ReviseLotHandler
{
    public function __construct(
        private LotRepository $lots,
        private CategoryRepository $categories,
    ) {}

    /**
     * @throws LotNotFound
     * @throws LotRejected
     */
    public function __invoke(ReviseLot $command): void
    {
        $id = LotId::fromString($command->lotId);
        $lot = $this->lots->get($id);

        // Someone else's lot is not theirs to see, let alone to edit, so this
        // answers the way a missing one does.
        if (!$lot->isOwnedBy(SellerId::fromString($command->sellerId))) {
            throw LotNotFound::withId($id);
        }

        $categoryId = CategoryId::fromString($command->categoryId);
        $this->categories->get($categoryId);

        if ($this->categories->hasChildren($categoryId)) {
            throw LotRejected::categoryHasChildren();
        }

        $lot->revise(
            $categoryId,
            LotTitle::fromString($command->title),
            LotDescription::fromString($command->description),
            Money::ofMinor($command->startingPriceMinor, $command->currency),
            null === $command->reservePriceMinor
                ? null
                : Money::ofMinor($command->reservePriceMinor, $command->currency),
        );

        $this->lots->save($lot);
    }
}
