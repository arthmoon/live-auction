<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Infrastructure\Totp\Totp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The published answers, run against our arithmetic.
 *
 * This is the whole justification for implementing TOTP rather than installing
 * it. An implementation that agrees with the RFC on every vector it ships is
 * not "rolling your own crypto"; one that has never been compared to them is,
 * whoever wrote it.
 */
#[CoversClass(Totp::class)]
final class TotpTest extends TestCase
{
    /** RFC 4226 and RFC 6238 both use this as the SHA-1 secret. */
    private const string SECRET = '12345678901234567890';

    /**
     * RFC 4226, Appendix D: the first ten HOTP values, counted by event rather
     * than by time. The counter is the counter either way.
     */
    #[DataProvider('rfc4226')]
    public function testItAgreesWithRfc4226(int $counter, string $expected): void
    {
        self::assertSame($expected, Totp::codeAt(self::SECRET, $counter, 6));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function rfc4226(): iterable
    {
        yield 'counter 0' => [0, '755224'];
        yield 'counter 1' => [1, '287082'];
        yield 'counter 2' => [2, '359152'];
        yield 'counter 3' => [3, '969429'];
        yield 'counter 4' => [4, '338314'];
        yield 'counter 5' => [5, '254676'];
        yield 'counter 6' => [6, '287922'];
        yield 'counter 7' => [7, '162583'];
        yield 'counter 8' => [8, '399871'];
        yield 'counter 9' => [9, '520489'];
    }

    /**
     * RFC 6238, Appendix B. Eight digits rather than our six, which is the
     * point: the truncation has to be right before the modulo narrows it, and
     * six digits would hide a wrong answer in the two it throws away.
     */
    #[DataProvider('rfc6238')]
    public function testItAgreesWithRfc6238(int $timestamp, string $expected): void
    {
        self::assertSame($expected, Totp::codeAt(self::SECRET, Totp::stepAt($timestamp, 30), 8));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function rfc6238(): iterable
    {
        yield '1970-01-01' => [59, '94287082'];
        yield '2005-03-18 one' => [1111111109, '07081804'];
        yield '2005-03-18 two' => [1111111111, '14050471'];
        yield '2009-02-13' => [1234567890, '89005924'];
        yield '2033-05-18' => [2000000000, '69279037'];
        yield '2603-10-11' => [20000000000, '65353130'];
    }

    /**
     * The step is floor, so every instant inside one period gives the same
     * code — which is why replay protection counts steps rather than codes.
     */
    public function testEveryInstantInAPeriodIsTheSameStep(): void
    {
        self::assertSame(1, Totp::stepAt(30, 30));
        self::assertSame(1, Totp::stepAt(59, 30));
        self::assertSame(2, Totp::stepAt(60, 30));
    }

    public function testCodesArePaddedToTheFullWidth(): void
    {
        // Found by looking for a counter whose value is short: without padding
        // this comes back as five characters and never matches anything.
        $short = null;
        for ($counter = 0; $counter < 500; ++$counter) {
            $code = Totp::codeAt(self::SECRET, $counter, 6);

            if (str_starts_with($code, '0')) {
                $short = $code;

                break;
            }
        }

        self::assertNotNull($short, 'No leading-zero code in 500 counters, which would be suspicious in itself.');
        self::assertSame(6, \strlen($short));
    }
}
