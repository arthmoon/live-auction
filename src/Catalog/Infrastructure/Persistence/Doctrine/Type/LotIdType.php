<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\LotId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<LotId>
 */
final class LotIdType extends AbstractAggregateIdType
{
    public const string NAME = 'catalog_lot_id';

    protected function idClass(): string
    {
        return LotId::class;
    }
}
