<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\CategoryId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<CategoryId>
 */
final class CategoryIdType extends AbstractAggregateIdType
{
    public const string NAME = 'catalog_category_id';

    protected function idClass(): string
    {
        return CategoryId::class;
    }
}
