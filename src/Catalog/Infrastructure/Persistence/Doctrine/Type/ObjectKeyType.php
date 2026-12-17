<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\ObjectKey;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<ObjectKey>
 */
final class ObjectKeyType extends AbstractStringValueType
{
    public const string NAME = 'catalog_object_key';

    protected function valueClass(): string
    {
        return ObjectKey::class;
    }

    protected function fromString(string $value): ObjectKey
    {
        return ObjectKey::fromString($value);
    }

    protected function maxLength(): int
    {
        // lots/<uuid>/<uuid>.webp is 84; the rest is room for a layout that
        // changes without a migration.
        return 255;
    }
}
