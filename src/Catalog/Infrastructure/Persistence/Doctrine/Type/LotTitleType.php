<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\LotTitle;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<LotTitle>
 */
final class LotTitleType extends AbstractStringValueType
{
    public const string NAME = 'catalog_lot_title';

    protected function valueClass(): string
    {
        return LotTitle::class;
    }

    protected function fromString(string $value): LotTitle
    {
        return LotTitle::fromString($value);
    }

    protected function maxLength(): int
    {
        return LotTitle::MAX_LENGTH;
    }
}
