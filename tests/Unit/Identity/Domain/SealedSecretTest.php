<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\SealedSecret;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SealedSecret::class)]
final class SealedSecretTest extends TestCase
{
    public function testItCarriesTheCiphertextUntouched(): void
    {
        // Whatever the cipher produced, down to the padding: trimming it here
        // would hand the adapter bytes it never sealed.
        $ciphertext = ' AAAA/BBBB+CCCC== ';

        self::assertSame($ciphertext, SealedSecret::fromString($ciphertext)->value);
    }

    /**
     * An empty column is not an empty secret, it is a row that was written
     * wrong. Letting it through means the failure surfaces later, inside the
     * cipher, as something that reads like a key problem.
     */
    #[DataProvider('nothing')]
    public function testNothingIsNotASecret(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A sealed secret must not be empty.');

        SealedSecret::fromString($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nothing(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'a newline' => ["\n"];
    }
}
