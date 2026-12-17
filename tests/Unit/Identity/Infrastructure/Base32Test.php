<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Infrastructure\Totp\Base32;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Base32::class)]
final class Base32Test extends TestCase
{
    /**
     * RFC 4648, section 10. Every padding length appears, which is the part
     * that is easy to get wrong.
     */
    #[DataProvider('rfc4648')]
    public function testItAgreesWithRfc4648(string $plain, string $encoded): void
    {
        self::assertSame($encoded, Base32::encode($plain));
        self::assertSame($plain, Base32::decode($encoded));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rfc4648(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'f' => ['f', 'MY======'];
        yield 'fo' => ['fo', 'MZXQ===='];
        yield 'foo' => ['foo', 'MZXW6==='];
        yield 'foob' => ['foob', 'MZXW6YQ='];
        yield 'fooba' => ['fooba', 'MZXW6YTB'];
        yield 'foobar' => ['foobar', 'MZXW6YTBOI======'];
    }

    /**
     * Authenticator apps strip the padding and people retype secrets in
     * whatever case their keyboard is in. Both have to decode to the same
     * bytes, or a hand-typed secret produces codes we never accept.
     */
    public function testUnpaddedAndLowercaseInputDecodeTheSame(): void
    {
        self::assertSame('foobar', Base32::decode('MZXW6YTBOI'));
        self::assertSame('foobar', Base32::decode('mzxw6ytboi'));
    }

    public function testTwentyRandomBytesSurviveTheRoundTrip(): void
    {
        $bytes = random_bytes(20);

        self::assertSame($bytes, Base32::decode(Base32::encode($bytes)));
    }

    public function testACharacterOutsideTheAlphabetIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Not base32');

        // 1, 8 and 0 are absent from base32 precisely because they are read as
        // l, B and O — so arriving here means a transcription error, not data.
        Base32::decode('MZXW6YTB01');
    }
}
