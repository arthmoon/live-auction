<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * One of the codes handed over when the second factor is switched on, to be
 * kept somewhere that is not the phone.
 *
 * 130 bits, from random_int, in Crockford's base32 — an alphabet without I,
 * L, O and U, so that nothing in a printed code can be read two ways and the
 * word that rhymes with "duck" cannot appear in it. Grouped in fours because
 * the person typing this has lost their phone and is already having a bad day.
 *
 * Long on purpose. A ten-character code is about fifty bits, which is cheap to
 * grind through offline once the table leaks, and would have to be stored under
 * a slow hash. At 130 bits the same sha256 that protects a OneTimeToken is
 * right, and the reasoning for it is already written there.
 */
final readonly class RecoveryCode
{
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int LENGTH = 26;

    private const int GROUP = 4;

    private function __construct(
        #[SensitiveParameter]
        public string $value,
    ) {}

    public static function generate(): self
    {
        // Drawn a character at a time rather than packed out of random_bytes.
        // Both give the same 130 bits; this one has no bit arithmetic to get
        // wrong, and no padding constant that a reader has to check against the
        // byte count. random_int is the CSPRNG either way.
        // Indexed as an array, not as a string. A string takes a negative
        // offset as "counting from the end", so an off-by-one in the bound
        // would quietly keep producing valid-looking codes with one character
        // over-represented — a bias no test can see. An array just has no such
        // key, and says so.
        $alphabet = str_split(self::ALPHABET);

        $code = '';
        for ($i = 0; $i < self::LENGTH; ++$i) {
            $code .= $alphabet[random_int(0, \count($alphabet) - 1)];
        }

        return new self(implode('-', str_split($code, self::GROUP)));
    }

    /**
     * Accepts what the person typed: any case, any grouping, any spacing. The
     * code is a secret, not a format, and refusing it over a missing dash would
     * be refusing the right answer.
     */
    public static function fromString(#[SensitiveParameter] string $value): self
    {
        $normalised = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $value) ?? '');

        // Crockford's other half: the excluded letters are not errors, they are
        // misreadings. Someone copying a printed code will type O for 0 and l
        // for 1, and the alphabet exists precisely so that we can know what
        // they meant.
        $normalised = strtr($normalised, ['I' => '1', 'L' => '1', 'O' => '0']);

        if (1 !== preg_match('/^[' . self::ALPHABET . ']{' . self::LENGTH . '}$/', $normalised)) {
            throw new InvalidArgumentException('A recovery code must be ' . self::LENGTH . ' base32 characters.');
        }

        return new self(implode('-', str_split($normalised, self::GROUP)));
    }

    public function hash(): TokenHash
    {
        // Hashed over the canonical form, so that what was stored at enrolment
        // and what arrives at sign-in are the same string whatever the person
        // typed.
        return TokenHash::ofSecret($this->value);
    }
}
