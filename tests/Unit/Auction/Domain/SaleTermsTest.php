<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auction\Domain;

use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\SellerId;
use App\Shared\Domain\Money\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Terms that arrive from another context are checked again on the way in.
 * Catalog validates them too; that is its rule about its data, and this is
 * Auction's about what it is prepared to sell on.
 */
#[CoversClass(SaleTerms::class)]
final class SaleTermsTest extends TestCase
{
    private const string SELLER = '01940000-0000-7000-8000-00000000aaaa';

    public function testTermsNameASellerAStartAndPerhapsAReserve(): void
    {
        $seller = SellerId::generate();

        $terms = SaleTerms::of($seller, Money::ofMinor(50000, 'EUR'), Money::ofMinor(75000, 'EUR'));

        self::assertTrue($terms->sellerId->equals($seller));
        self::assertTrue($terms->startingPrice->equals(Money::ofMinor(50000, 'EUR')));
        self::assertTrue($terms->reservePrice?->equals(Money::ofMinor(75000, 'EUR')) ?? false);
    }

    public function testALotNeedNotHaveAReserve(): void
    {
        $terms = SaleTerms::of(SellerId::generate(), Money::ofMinor(50000, 'EUR'), null);

        self::assertNull($terms->reservePrice);
    }

    public function testAReserveEqualToTheStartIsAllowed(): void
    {
        $terms = SaleTerms::of(SellerId::generate(), Money::ofMinor(50000, 'EUR'), Money::ofMinor(50000, 'EUR'));

        self::assertTrue($terms->reservePrice?->equals($terms->startingPrice) ?? false);
    }

    public function testASaleCannotStartAtNothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('start above nothing');

        SaleTerms::of(SellerId::generate(), Money::ofMinor(0, 'EUR'), null);
    }

    public function testTheSmallestStartIsOneMinorUnit(): void
    {
        $terms = SaleTerms::of(SellerId::generate(), Money::ofMinor(1, 'EUR'), null);

        self::assertSame(1, $terms->startingPrice->minorAmount());
    }

    /**
     * Met by the first bid, which makes it no reserve at all.
     */
    public function testAReserveBelowTheStartIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no reserve at all');

        SaleTerms::of(SellerId::generate(), Money::ofMinor(50000, 'EUR'), Money::ofMinor(49999, 'EUR'));
    }

    /**
     * Caught before the comparison, which would otherwise fail inside the
     * money library with a message about currencies rather than about a sale.
     */
    public function testAReserveInAnotherCurrencyIsRefusedInOurOwnWords(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('currency the lot is sold in');

        SaleTerms::of(SellerId::generate(), Money::ofMinor(50000, 'EUR'), Money::ofMinor(60000, 'USD'));
    }

    public function testTermsAreReadFromTheShapeTheyArriveIn(): void
    {
        $terms = SaleTerms::fromArray([
            'lotId' => 'ignored: the clearance already knows its lot',
            'sellerId' => self::SELLER,
            'startingPriceMinor' => 50000,
            'currency' => 'EUR',
            'reservePriceMinor' => 75000,
        ]);

        self::assertSame(self::SELLER, $terms->sellerId->value);
        self::assertSame(50000, $terms->startingPrice->minorAmount());
        self::assertSame('EUR', $terms->startingPrice->currency());
        $reserve = $terms->reservePrice;
        self::assertInstanceOf(Money::class, $reserve);
        self::assertSame(75000, $reserve->minorAmount());
        self::assertSame('EUR', $reserve->currency());
    }

    public function testNoReserveMayBeSaidOutLoudOrLeftOut(): void
    {
        $said = SaleTerms::fromArray(['sellerId' => self::SELLER, 'startingPriceMinor' => 50000, 'currency' => 'EUR', 'reservePriceMinor' => null]);
        $leftOut = SaleTerms::fromArray(['sellerId' => self::SELLER, 'startingPriceMinor' => 50000, 'currency' => 'EUR']);

        self::assertNull($said->reservePrice);
        self::assertNull($leftOut->reservePrice);
    }

    /**
     * Strict about types. A price that arrives as "50000" is a publisher
     * that has changed something, and the place to find that out is here.
     *
     * @param array<mixed> $data
     */
    #[DataProvider('unreadableTerms')]
    public function testTermsThatCannotBeReadAreRefused(array $data, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        SaleTerms::fromArray($data);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function unreadableTerms(): iterable
    {
        $good = ['sellerId' => self::SELLER, 'startingPriceMinor' => 50000, 'currency' => 'EUR', 'reservePriceMinor' => null];

        yield 'no seller' => [['sellerId' => null] + $good, 'name a seller'];
        yield 'a seller that is not text' => [['sellerId' => 7] + $good, 'name a seller'];
        yield 'no currency' => [['currency' => null] + $good, 'name a seller'];
        yield 'a currency that is not text' => [['currency' => 978] + $good, 'name a seller'];
        yield 'no starting price' => [['startingPriceMinor' => null] + $good, 'name a seller'];
        yield 'a starting price as text' => [['startingPriceMinor' => '50000'] + $good, 'name a seller'];
        yield 'a starting price with a fraction' => [['startingPriceMinor' => 500.5] + $good, 'name a seller'];
        yield 'a reserve as text' => [['reservePriceMinor' => '75000'] + $good, 'whole number of minor units'];
        yield 'a reserve with a fraction' => [['reservePriceMinor' => 750.5] + $good, 'whole number of minor units'];
        yield 'a seller id that is not an id' => [['sellerId' => 'the-seller'] + $good, 'not a valid'];
        yield 'a start of nothing' => [['startingPriceMinor' => 0] + $good, 'start above nothing'];
        yield 'a reserve below the start' => [['reservePriceMinor' => 100] + $good, 'no reserve at all'];
    }

    /**
     * Written as one value and read back as itself, with and without a
     * reserve.
     */
    #[DataProvider('reserves')]
    public function testTermsSurviveBeingWrittenDown(?int $reserveMinor): void
    {
        $terms = SaleTerms::of(
            SellerId::fromString(self::SELLER),
            Money::ofMinor(50000, 'EUR'),
            null === $reserveMinor ? null : Money::ofMinor($reserveMinor, 'EUR'),
        );

        $read = SaleTerms::fromString((string) $terms);

        self::assertSame($terms->toArray(), $read->toArray());
        self::assertSame(
            ['sellerId' => self::SELLER, 'startingPriceMinor' => 50000, 'currency' => 'EUR', 'reservePriceMinor' => $reserveMinor],
            $read->toArray(),
        );
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function reserves(): iterable
    {
        yield 'with a reserve' => [75000];
        yield 'without one' => [null];
    }

    public function testTheWrittenFormIsPlainJson(): void
    {
        $terms = SaleTerms::of(SellerId::fromString(self::SELLER), Money::ofMinor(50000, 'EUR'), null);

        self::assertJsonStringEqualsJsonString(
            '{"sellerId":"' . self::SELLER . '","startingPriceMinor":50000,"currency":"EUR","reservePriceMinor":null}',
            (string) $terms,
        );
    }

    /**
     * A row edited by hand must not come back as terms nobody checked.
     */
    #[DataProvider('unreadableColumns')]
    public function testAStoredValueThatIsNotTermsIsRefused(string $stored): void
    {
        $this->expectException(InvalidArgumentException::class);

        SaleTerms::fromString($stored);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableColumns(): iterable
    {
        yield 'not json' => ['fifty euros'];
        yield 'empty' => [''];
        yield 'json, but a number' => ['50000'];
        yield 'json, but text' => ['"EUR"'];
        yield 'json, but null' => ['null'];
        yield 'an object with nothing in it' => ['{}'];
    }
}
