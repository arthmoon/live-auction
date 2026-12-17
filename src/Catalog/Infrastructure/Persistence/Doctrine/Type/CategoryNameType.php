<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\CategoryName;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<CategoryName>
 */
final class CategoryNameType extends AbstractStringValueType
{
    public const string NAME = 'catalog_category_name';

    protected function valueClass(): string
    {
        return CategoryName::class;
    }

    protected function fromString(string $value): CategoryName
    {
        return CategoryName::fromString($value);
    }

    protected function maxLength(): int
    {
        return CategoryName::MAX_LENGTH;
    }
}
