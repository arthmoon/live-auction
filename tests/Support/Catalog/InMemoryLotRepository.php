<?php

declare(strict_types=1);

namespace App\Tests\Support\Catalog;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotStatus;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotRepository;

final class InMemoryLotRepository implements LotRepository
{
    /** @var array<string, Lot> */
    private array $lots = [];

    public function save(Lot $lot): void
    {
        $this->lots[$lot->id()->value] = $lot;
    }

    public function get(LotId $id): Lot
    {
        return $this->lots[$id->value] ?? throw LotNotFound::withId($id);
    }

    public function hasAnyIn(CategoryId $categoryId): bool
    {
        return array_any($this->lots, fn(Lot $lot): bool => $lot->categoryId()->equals($categoryId));
    }

    public function findForSeller(SellerId $sellerId): array
    {
        $lots = array_values(array_filter(
            $this->lots,
            static fn(Lot $lot): bool => $lot->isOwnedBy($sellerId),
        ));

        usort($lots, static fn(Lot $a, Lot $b): int => $b->createdAt() <=> $a->createdAt());

        return $lots;
    }

    public function findAwaitingReview(): array
    {
        $lots = array_values(array_filter(
            $this->lots,
            static fn(Lot $lot): bool => LotStatus::UnderReview === $lot->status(),
        ));

        usort($lots, static fn(Lot $a, Lot $b): int => $a->submittedAt() <=> $b->submittedAt());

        return $lots;
    }

    public function count(): int
    {
        return \count($this->lots);
    }
}
