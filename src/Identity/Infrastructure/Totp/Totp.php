<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Totp;

use RuntimeException;
use SensitiveParameter;

/**
 * RFC 4226's HOTP, counted in RFC 6238's time steps. Nothing else.
 *
 * Kept apart from the adapter that seals secrets so that this can be checked
 * against the RFCs' own test vectors — which is the honest answer to "did you
 * roll your own crypto?". hash_hmac is the primitive; this is the arithmetic
 * the RFC specifies around it, and TotpTest runs the published answers.
 */
final class Totp
{
    /**
     * Section 5.3: HMAC the counter, take the low nibble of the last byte as an
     * offset, read four bytes from there, drop the sign bit, keep the last
     * $digits decimal digits.
     *
     * The sign bit goes because the reference implementation is Java, where
     * ints are signed and a leading 1 would have made the number negative.
     */
    public static function codeAt(#[SensitiveParameter] string $secret, int $step, int $digits): string
    {
        $mac = hash_hmac('sha1', pack('J', $step), $secret, true);

        $offset = \ord($mac[19]) & 0x0F;
        $truncated = unpack('N', substr($mac, $offset, 4));

        if (false === $truncated || !\is_int($truncated[1] ?? null)) {
            throw new RuntimeException('SHA-1 did not produce twenty bytes, which cannot happen.');
        }

        $number = $truncated[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 10 ** $digits), $digits, '0', STR_PAD_LEFT);
    }

    public static function stepAt(int $timestamp, int $stepSeconds): int
    {
        return intdiv($timestamp, $stepSeconds);
    }
}
