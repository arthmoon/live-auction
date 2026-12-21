<?php

declare(strict_types=1);

namespace App\Tests\Support\Auction;

use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\SellerId;
use App\Shared\Domain\Money\Money;

/**
 * Terms of sale for tests that need a lot to be sellable and do not care on
 * what terms. A test that does care spells them out.
 */
final class Terms
{
    public static function any(): SaleTerms
    {
        return self::startingAt(50000);
    }

    /**
     * Ten euros, in the currency of the terms above.
     */
    public static function increment(): Money
    {
        return Money::ofMinor(1000, 'EUR');
    }

    public static function startingAt(int $minor, ?int $reserveMinor = null): SaleTerms
    {
        return SaleTerms::of(
            SellerId::generate(),
            Money::ofMinor($minor, 'EUR'),
            null === $reserveMinor ? null : Money::ofMinor($reserveMinor, 'EUR'),
        );
    }
}
