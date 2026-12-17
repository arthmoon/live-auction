<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Totp;

use InvalidArgumentException;

/**
 * RFC 4648 base32, because that is the alphabet every authenticator app reads.
 *
 * Here rather than in a dependency for one reason: it is forty lines with
 * official test vectors, and the vectors are in Base32Test. A library would be
 * a supply-chain entry and an upgrade path for something that has not changed
 * since 2006.
 */
final class Base32
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function encode(string $bytes): string
    {
        if ('' === $bytes) {
            return '';
        }

        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(\ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $chunks = str_split($bits, 5);
        $last = \count($chunks) - 1;
        $chunks[$last] = str_pad($chunks[$last], 5, '0', STR_PAD_RIGHT);

        $encoded = '';
        foreach ($chunks as $chunk) {
            // bindec() widens to float past 2^63. Five bits never get there,
            // and saying so is cheaper than leaving the reader to work it out.
            $encoded .= self::ALPHABET[(int) bindec($chunk)];
        }

        // Padded to a multiple of eight characters, which is what the RFC's
        // vectors expect even though every authenticator strips it again.
        return str_pad($encoded, (int) (ceil(\strlen($encoded) / 8) * 8), '=');
    }

    public static function decode(string $encoded): string
    {
        $encoded = strtoupper(rtrim($encoded, '='));

        if ('' === $encoded) {
            return '';
        }

        $bits = '';
        foreach (str_split($encoded) as $character) {
            $index = strpos(self::ALPHABET, $character);

            if (false === $index) {
                throw new InvalidArgumentException('Not base32: ' . $character);
            }

            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        // Trailing bits that do not make a whole byte are padding, not data.
        foreach (str_split(substr($bits, 0, intdiv(\strlen($bits), 8) * 8), 8) as $chunk) {
            $bytes .= \chr((int) bindec($chunk));
        }

        return $bytes;
    }
}
