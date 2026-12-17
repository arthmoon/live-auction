<?php

declare(strict_types=1);

namespace App\Tests\Support\Catalog;

use App\Catalog\Domain\Model\ImageStatus;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Repository\LotImageRepository;

final class InMemoryLotImageRepository implements LotImageRepository
{
    /** @var array<string, LotImage> */
    private array $images = [];

    public function save(LotImage $image): void
    {
        $this->images[$image->id()->value] = $image;
    }

    public function findById(LotImageId $id): ?LotImage
    {
        return $this->images[$id->value] ?? null;
    }

    public function countFor(LotId $lotId): int
    {
        return \count(array_filter(
            $this->images,
            static fn(LotImage $image): bool => $image->lotId()->equals($lotId)
                && ImageStatus::Refused !== $image->status(),
        ));
    }

    public function findForLot(LotId $lotId): array
    {
        $images = array_values(array_filter(
            $this->images,
            static fn(LotImage $image): bool => $image->lotId()->equals($lotId),
        ));

        usort($images, static fn(LotImage $a, LotImage $b): int => $a->position() <=> $b->position());

        return $images;
    }
}
