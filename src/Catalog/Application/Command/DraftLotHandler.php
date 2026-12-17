<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotDescription;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotTitle;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\CategoryRepository;
use App\Catalog\Domain\Repository\LotRepository;
use App\Shared\Domain\Money\Money;
use Psr\Clock\ClockInterface;

final readonly class DraftLotHandler
{
    public function __construct(
        private LotRepository $lots,
        private CategoryRepository $categories,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws LotRejected
     */
    public function __invoke(DraftLot $command): LotId
    {
        $categoryId = $this->leafCategory($command->categoryId, $this->categories);

        $lot = Lot::draft(
            LotId::generate(),
            SellerId::fromString($command->sellerId),
            $categoryId,
            LotTitle::fromString($command->title),
            LotDescription::fromString($command->description),
            Money::ofMinor($command->startingPriceMinor, $command->currency),
            null === $command->reservePriceMinor
                ? null
                : Money::ofMinor($command->reservePriceMinor, $command->currency),
            $this->clock->now(),
        );

        $this->lots->save($lot);

        return $lot->id();
    }

    /**
     * Shared with ReviseLotHandler through a trait would be one way; a second
     * call here is the other, and three lines do not earn a trait.
     *
     * @throws LotRejected
     */
    private function leafCategory(string $categoryId, CategoryRepository $categories): CategoryId
    {
        $id = CategoryId::fromString($categoryId);

        // get() first, so an id that is not a category says so rather than
        // coming back as "this category has children".
        $categories->get($id);

        if ($categories->hasChildren($id)) {
            throw LotRejected::categoryHasChildren();
        }

        return $id;
    }
}
