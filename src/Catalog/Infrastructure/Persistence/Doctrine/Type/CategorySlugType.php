<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\CategorySlug;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<CategorySlug>
 */
final class CategorySlugType extends AbstractStringValueType
{
    public const string NAME = 'catalog_category_slug';

    protected function valueClass(): string
    {
        return CategorySlug::class;
    }

    protected function fromString(string $value): CategorySlug
    {
        return CategorySlug::fromString($value);
    }

    protected function maxLength(): int
    {
        return CategorySlug::MAX_LENGTH;
    }
}
