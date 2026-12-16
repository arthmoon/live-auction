<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\HashedPassword;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(HashedPassword::class)]
final class HashedPasswordTest extends TestCase
{
    public function testItCarriesTheHashUnchanged(): void
    {
        $hash = '$2y$13$abcdefghijklmnopqrstuv';

        self::assertSame($hash, HashedPassword::fromHash($hash)->value);
        self::assertSame($hash, (string) HashedPassword::fromHash($hash));
    }

    /**
     * An empty hash would make every password match nothing, or — depending on
     * the verifier — everything. Neither is a failure anyone would notice until
     * it mattered.
     */
    #[DataProvider('notAHash')]
    public function testItRefusesAnEmptyHash(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be empty');

        HashedPassword::fromHash($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAHash(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'tab and newline' => ["\t\n"];
    }

    public function testComparisonIsByValue(): void
    {
        $a = HashedPassword::fromHash('$2y$13$same');
        $b = HashedPassword::fromHash('$2y$13$same');

        self::assertTrue($a->equals($b));
        self::assertFalse($a->equals(HashedPassword::fromHash('$2y$13$different')));
    }

    /**
     * Whitespace is rejected, not trimmed: a hash that needed trimming did not
     * come from a hasher, and silently repairing it would hide where it did
     * come from.
     */
    public function testASurroundedHashKeepsItsWhitespace(): void
    {
        self::assertSame('  $2y$13$x  ', HashedPassword::fromHash('  $2y$13$x  ')->value);
    }
}
