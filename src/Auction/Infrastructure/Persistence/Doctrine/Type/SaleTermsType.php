<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\SaleTerms;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<SaleTerms>
 */
final class SaleTermsType extends AbstractStringValueType
{
    public const string NAME = 'auction_sale_terms';

    protected function valueClass(): string
    {
        return SaleTerms::class;
    }

    protected function fromString(string $value): SaleTerms
    {
        return SaleTerms::fromString($value);
    }

    /**
     * Unused: the value is text. A seller id, a currency and two integers
     * are short, but "short" is not a bound anybody chose.
     */
    protected function maxLength(): int
    {
        return 0;
    }

    protected function isText(): bool
    {
        return true;
    }
}
