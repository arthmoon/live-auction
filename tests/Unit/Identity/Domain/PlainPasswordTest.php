<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\PlainPassword;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlainPassword::class)]
final class PlainPasswordTest extends TestCase
{
    public function testExactlyTheMinimumIsAccepted(): void
    {
        $value = str_repeat('a', PlainPassword::MIN_LENGTH);

        self::assertSame($value, PlainPassword::fromString($value)->value);
    }

    public function testOneCharacterShortIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 12 characters');

        PlainPassword::fromString(str_repeat('a', PlainPassword::MIN_LENGTH - 1));
    }

    public function testExactlyTheMaximumIsAccepted(): void
    {
        $value = str_repeat('a', PlainPassword::MAX_LENGTH);

        self::assertSame($value, PlainPassword::fromString($value)->value);
    }

    /**
     * The upper bound is the hasher's, not ours. Catching it here turns a 500
     * from deep inside the adapter into something the person can act on.
     */
    public function testOneCharacterTooLongIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 4096 characters');

        PlainPassword::fromString(str_repeat('a', PlainPassword::MAX_LENGTH + 1));
    }

    /**
     * Twelve characters of Cyrillic are twenty-four bytes. strlen would call
     * this a long password and, one character shorter, would let a ten-
     * character one through — which is the same bug in the other direction.
     */
    public function testLengthIsCountedInCharactersNotBytes(): void
    {
        $twelve = str_repeat('я', 12);
        self::assertSame(24, \strlen($twelve), 'The fixture only proves anything if these are multi-byte.');

        self::assertSame($twelve, PlainPassword::fromString($twelve)->value);

        $this->expectException(InvalidArgumentException::class);
        PlainPassword::fromString(str_repeat('я', 11));
    }

    public function testWhitespaceIsNotTrimmedAway(): void
    {
        // A passphrase may legitimately contain spaces, and trimming would
        // silently change what the person typed into something else.
        $value = '  twelve ch  ';

        self::assertSame($value, PlainPassword::fromString($value)->value);
    }
}
