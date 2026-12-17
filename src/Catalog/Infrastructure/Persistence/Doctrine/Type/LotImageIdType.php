<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\LotImageId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<LotImageId>
 */
final class LotImageIdType extends AbstractAggregateIdType
{
    public const string NAME = 'catalog_lot_image_id';

    protected function idClass(): string
    {
        return LotImageId::class;
    }
}
