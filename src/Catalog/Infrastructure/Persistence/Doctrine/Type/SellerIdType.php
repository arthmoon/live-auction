<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\SellerId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<SellerId>
 */
final class SellerIdType extends AbstractAggregateIdType
{
    public const string NAME = 'catalog_seller_id';

    protected function idClass(): string
    {
        return SellerId::class;
    }
}
