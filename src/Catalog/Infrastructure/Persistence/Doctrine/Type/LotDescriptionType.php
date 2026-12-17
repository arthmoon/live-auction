<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\LotDescription;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<LotDescription>
 */
final class LotDescriptionType extends AbstractStringValueType
{
    public const string NAME = 'catalog_lot_description';

    protected function valueClass(): string
    {
        return LotDescription::class;
    }

    protected function fromString(string $value): LotDescription
    {
        return LotDescription::fromString($value);
    }

    protected function maxLength(): int
    {
        return LotDescription::MAX_LENGTH;
    }

    protected function isText(): bool
    {
        return true;
    }
}
