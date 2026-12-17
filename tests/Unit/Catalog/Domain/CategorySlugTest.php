<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Model\CategoryName;
use App\Catalog\Domain\Model\CategorySlug;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CategorySlug::class)]
#[CoversClass(CategoryName::class)]
final class CategorySlugTest extends TestCase
{
    public function testItKeepsWhatItWasGiven(): void
    {
        self::assertSame('fine-art', CategorySlug::fromString('fine-art')->value);
        self::assertSame('fine-art', (string) CategorySlug::fromString('  FINE-ART  '));
    }

    #[DataProvider('notSlugs')]
    public function testWhatIsNotASlug(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('lowercase words joined by single hyphens');

        CategorySlug::fromString($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notSlugs(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['fine art'];
        yield 'underscores' => ['fine_art'];
        yield 'leading hyphen' => ['-fine-art'];
        yield 'trailing hyphen' => ['fine-art-'];
        yield 'doubled hyphen' => ['fine--art'];
        yield 'punctuation' => ['fine-art!'];
        yield 'non-latin' => ['изобразительное-искусство'];
    }

    public function testTooLongIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 140 characters');

        CategorySlug::fromString(str_repeat('a', CategorySlug::MAX_LENGTH + 1));
    }

    public function testExactlyTheLimitIsAccepted(): void
    {
        $value = str_repeat('a', CategorySlug::MAX_LENGTH);

        self::assertSame($value, CategorySlug::fromString($value)->value);
    }

    #[DataProvider('names')]
    public function testDerivingOneFromAName(string $name, string $expected): void
    {
        self::assertSame($expected, CategorySlug::fromName(CategoryName::fromString($name))->value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'one word' => ['Watches', 'watches'];
        yield 'two words' => ['Fine Art', 'fine-art'];
        yield 'an ampersand' => ['Watches & Clocks', 'watches-clocks'];
        yield 'punctuation at the end' => ['Jewellery!', 'jewellery'];
        yield 'digits survive' => ['20th Century Design', '20th-century-design'];
    }

    /**
     * Deliberately a refusal rather than a guess. A transliteration table
     * would produce an address nobody chose, and the first person to notice
     * would be whoever had to link to "kategoriya-1".
     */
    public function testANameInAnotherScriptMustBeGivenASlugByHand(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CategorySlug::fromName(CategoryName::fromString('Живопись'));
    }

    public function testANameIsCollapsedNotMerelyTrimmed(): void
    {
        self::assertSame('Fine Art', CategoryName::fromString("  Fine \n  Art  ")->value);
    }

    public function testANameMustNotBeEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be empty');

        CategoryName::fromString("   \n ");
    }

    /**
     * Counted in characters, not bytes. A hundred and twenty Cyrillic letters
     * are two hundred and forty bytes, so strlen would refuse a name that is
     * exactly as long as the rule allows — and the limit is about what a
     * person reads, not about storage.
     */
    public function testTheLimitIsCountedInCharacters(): void
    {
        $value = str_repeat('я', CategoryName::MAX_LENGTH);
        self::assertSame(240, \strlen($value), 'The fixture only proves anything if these are multi-byte.');

        self::assertSame($value, CategoryName::fromString($value)->value);
    }

    public function testExactlyTheNameLimitIsAccepted(): void
    {
        $value = str_repeat('a', CategoryName::MAX_LENGTH);

        self::assertSame($value, CategoryName::fromString($value)->value);
    }

    public function testANameTooLongIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 120 characters');

        CategoryName::fromString(str_repeat('a', CategoryName::MAX_LENGTH + 1));
    }

    public function testTwoSlugsWithTheSameTextAreTheSameSlug(): void
    {
        self::assertTrue(CategorySlug::fromString('fine-art')->equals(CategorySlug::fromString('FINE-ART')));
        self::assertFalse(CategorySlug::fromString('fine-art')->equals(CategorySlug::fromString('watches')));
    }

    public function testTwoNamesWithTheSameTextAreTheSameName(): void
    {
        self::assertTrue(CategoryName::fromString('Watches')->equals(CategoryName::fromString(' Watches ')));
        self::assertFalse(CategoryName::fromString('Watches')->equals(CategoryName::fromString('Clocks')));
    }
}
