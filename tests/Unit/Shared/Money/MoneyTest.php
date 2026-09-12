<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Money;

use App\Shared\Domain\Money\Money;
use Brick\Money\Exception\MoneyMismatchException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Money::class)]
final class MoneyTest extends TestCase
{
    public function testItIsBuiltFromMinorUnits(): void
    {
        $price = Money::ofMinor(12_500_00, 'EUR');

        self::assertSame(1_250_000, $price->minorAmount());
        self::assertSame('EUR', $price->currency());
    }

    public function testItAddsAndSubtractsWithoutLosingPrecision(): void
    {
        $current = Money::ofMinor(10_000_00, 'EUR');
        $increment = Money::ofMinor(1_00, 'EUR');

        self::assertSame(1_000_100, $current->plus($increment)->minorAmount());
        self::assertSame(999_900, $current->minus($increment)->minorAmount());
    }

    /**
     * The reason Money exists. A hundred increments of one cent must be exactly
     * one euro — not 0.9999999999999999 of one.
     */
    public function testRepeatedSmallIncrementsDoNotDrift(): void
    {
        $total = Money::zero('EUR');

        for ($i = 0; $i < 100; ++$i) {
            $total = $total->plus(Money::ofMinor(1, 'EUR'));
        }

        self::assertSame(100, $total->minorAmount());
        self::assertTrue($total->equals(Money::of('1.00', 'EUR')));
    }

    public function testMixingCurrenciesThrowsInsteadOfProducingANumber(): void
    {
        $this->expectException(MoneyMismatchException::class);

        Money::ofMinor(100, 'EUR')->plus(Money::ofMinor(100, 'RUB'));
    }

    public function testComparison(): void
    {
        $low = Money::ofMinor(100, 'EUR');
        $high = Money::ofMinor(200, 'EUR');

        self::assertTrue($high->isGreaterThan($low));
        self::assertTrue($low->isLessThan($high));
        self::assertTrue($low->isGreaterThanOrEqualTo(Money::ofMinor(100, 'EUR')));
        self::assertFalse($low->isGreaterThan(Money::ofMinor(100, 'EUR')));
    }

    public function testEqualityIsValueBased(): void
    {
        self::assertTrue(Money::ofMinor(500, 'EUR')->equals(Money::ofMinor(500, 'EUR')));
        self::assertFalse(Money::ofMinor(500, 'EUR')->equals(Money::ofMinor(500, 'USD')));
        self::assertFalse(Money::ofMinor(500, 'EUR')->equals(Money::ofMinor(501, 'EUR')));
    }

    #[DataProvider('bidIncrements')]
    public function testMultiplication(int $minor, int $factor, int $expected): void
    {
        self::assertSame($expected, Money::ofMinor($minor, 'EUR')->multipliedBy($factor)->minorAmount());
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function bidIncrements(): iterable
    {
        yield 'single step' => [100, 1, 100];
        yield 'ten steps' => [100, 10, 1000];
        yield 'zero steps' => [100, 0, 0];
    }

    public function testZeroAndPositive(): void
    {
        self::assertTrue(Money::zero('EUR')->isZero());
        self::assertFalse(Money::zero('EUR')->isPositive());
        self::assertTrue(Money::ofMinor(1, 'EUR')->isPositive());
    }
}
