<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\VerificationToken;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(VerificationToken::class)]
#[CoversClass(TokenHash::class)]
final class VerificationTokenTest extends TestCase
{
    public function testGeneratedTokensAreUniqueAndSafeInAUrl(): void
    {
        $tokens = [];

        for ($i = 0; $i < 200; ++$i) {
            $value = VerificationToken::generate()->value;

            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $value, 'A token travels in a link and must survive it unescaped.');
            self::assertGreaterThanOrEqual(43, mb_strlen($value), '256 bits of randomness, base64url-encoded.');

            $tokens[$value] = true;
        }

        self::assertCount(200, $tokens, 'Two accounts must never be issued the same token.');
    }

    public function testHashingIsDeterministicSoTheRowCanBeFound(): void
    {
        $token = VerificationToken::generate();

        self::assertTrue($token->hash()->equals($token->hash()));
        self::assertSame($token->hash()->value, VerificationToken::fromString($token->value)->hash()->value);
    }

    public function testDifferentTokensHashDifferently(): void
    {
        self::assertFalse(VerificationToken::generate()->hash()->equals(VerificationToken::generate()->hash()));
    }

    public function testTheHashIsNotTheToken(): void
    {
        $token = VerificationToken::generate();

        self::assertNotSame($token->value, $token->hash()->value, 'Storing the token itself would make a leaked table a set of working links.');
        self::assertSame(TokenHash::LENGTH, mb_strlen($token->hash()->value));
    }

    #[DataProvider('blank')]
    public function testItRefusesABlankToken(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        VerificationToken::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blank(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
    }

    public function testItSurvivesBeingPrinted(): void
    {
        $token = VerificationToken::generate();

        self::assertSame($token->value, (string) $token);
    }

    #[DataProvider('notAHash')]
    public function testHashRejectsAnythingThatIsNotOne(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        TokenHash::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAHash(): iterable
    {
        yield 'empty' => [''];
        yield 'too short' => [str_repeat('a', 63)];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'upper case' => [str_repeat('A', 64)];
        yield 'not hex' => [str_repeat('z', 64)];
    }

    public function testAHashRoundTripsThroughAString(): void
    {
        $hash = VerificationToken::generate()->hash();

        self::assertTrue($hash->equals(TokenHash::fromString($hash->value)));
        self::assertSame($hash->value, (string) $hash);
    }
}
