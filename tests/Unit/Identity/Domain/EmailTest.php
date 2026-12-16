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

    /**
     * The message is asserted, not just the exception class. Without it every
     * rejection path is interchangeable: delete the `throw` from the emptiness
     * check and validation still rejects the empty string further down, so the
     * test stays green while the rule it was written for is gone. Infection
     * found exactly that.
     */
    #[DataProvider('rejected')]
    public function testItRejects(string $input, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        Email::fromString($input);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejected(): iterable
    {
        yield 'empty' => ['', 'must not be empty'];
        yield 'only spaces' => ['   ', 'must not be empty'];
        yield 'no at sign' => ['bidder.example.com', 'is not a valid email address'];
        yield 'no domain' => ['bidder@', 'is not a valid email address'];
        yield 'no local part' => ['@example.com', 'is not a valid email address'];
        yield 'one over the limit' => [self::addressOfLength(Email::MAX_LENGTH + 1), 'must not exceed'];
    }

    /**
     * The boundary itself, which is where an off-by-one lives: with >= instead
     * of > the longest permitted address would be rejected, and nothing else in
     * the suite would notice.
     */
    public function testAnAddressOfExactlyTheMaximumLengthIsAccepted(): void
    {
        $address = $this->longestValidAddress();

        self::assertSame(Email::MAX_LENGTH, mb_strlen($address));
        self::assertSame(Email::MAX_LENGTH, mb_strlen(Email::fromString($address)->value));
    }

    /**
     * Length has to come from the domain: the local part is capped at 64, and
     * padding it instead produces an invalid address rather than a long one.
     * The domain is built from labels of at most 63 characters, because that
     * is the other cap, and a label of zero length is not an address at all.
     */
    private function longestValidAddress(): string
    {
        $local = str_repeat('a', 64);
        $domainLength = Email::MAX_LENGTH - mb_strlen($local) - 1;

        $labels = [];
        $remaining = $domainLength;

        while ($remaining > 0) {
            $take = min(63, $remaining);

            // Never leave exactly one character over: that becomes a dot with
            // nothing after it.
            if (1 === $remaining - $take) {
                --$take;
            }

            $labels[] = str_repeat('b', $take);
            $remaining -= $take;

            if ($remaining > 0) {
                --$remaining; // the separating dot
            }
        }

        return $local . '@' . implode('.', $labels);
    }

    /**
     * Only used past the limit, where the length guard rejects the input before
     * the validator ever sees it — so this does not need to be a valid address.
     */
    private static function addressOfLength(int $length): string
    {
        $domain = '@example.com';

        return str_repeat('a', $length - mb_strlen($domain)) . $domain;
    }

    public function testEqualityIgnoresTheSpelling(): void
    {
        self::assertTrue(Email::fromString('A@B.com')->equals(Email::fromString('a@b.com')));
        self::assertFalse(Email::fromString('a@b.com')->equals(Email::fromString('c@b.com')));
    }
}
