<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\SellerId;

interface LotRepository
{
    public function save(Lot $lot): void;

    /**
     * @throws LotNotFound
     */
    public function get(LotId $id): Lot;

    /**
     * Whether anything is filed here. Asked before a category is given a
     * child, because a category cannot both hold lots and hold categories.
     */
    public function hasAnyIn(CategoryId $categoryId): bool;

    /**
     * @return list<Lot>
     */
    public function findForSeller(SellerId $sellerId): array;

    /**
     * The curator's queue, oldest first: a lot that has waited longest is the
     * one a seller is wondering about.
     *
     * @return list<Lot>
     */
    public function findAwaitingReview(): array;
}
