<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\Email;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Email::class)]
final class EmailTest extends TestCase
{
    /**
     * Two spellings of one mailbox must not become two accounts. The unique
     * index is on the normalised string, so normalisation is a correctness
     * rule, not a tidiness habit.
     */
    #[DataProvider('equivalentSpellings')]
    public function testItNormalises(string $input): void
    {
        self::assertSame('bidder@example.com', Email::fromString($input)->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function equivalentSpellings(): iterable
    {
        yield 'already normal' => ['bidder@example.com'];
        yield 'upper case' => ['BIDDER@EXAMPLE.COM'];
        yield 'mixed case' => ['Bidder@Example.Com'];
        yield 'surrounded by spaces' => ['  bidder@example.com  '];
    }

    #[DataProvider('rejected')]
    public function testItRejects(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Email::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejected(): iterable
    {
        yield 'empty' => [''];
        yield 'only spaces' => ['   '];
        yield 'no at sign' => ['bidder.example.com'];
        yield 'no domain' => ['bidder@'];
        yield 'no local part' => ['@example.com'];
        yield 'too long' => [str_repeat('a', 310) . '@example.com'];
    }

    public function testEqualityIgnoresTheSpelling(): void
    {
        self::assertTrue(Email::fromString('A@B.com')->equals(Email::fromString('a@b.com')));
        self::assertFalse(Email::fromString('a@b.com')->equals(Email::fromString('c@b.com')));
    }
}
