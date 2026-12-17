<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;

interface LotImageRepository
{
    public function save(LotImage $image): void;

    public function findById(LotImageId $id): ?LotImage;

    /**
     * Counts awaited images as well as ready ones. A link handed out is a slot
     * taken: otherwise asking for twelve links and uploading nothing would let
     * the thirteenth through.
     */
    public function countFor(LotId $lotId): int;

    /**
     * In the order they were asked for. The first one is the cover, which is
     * why position is stored rather than derived from an upload time that the
     * application never sees.
     *
     * @return list<LotImage>
     */
    public function findForLot(LotId $lotId): array;
}
