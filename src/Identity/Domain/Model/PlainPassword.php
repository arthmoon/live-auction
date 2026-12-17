<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * A password a person has just chosen, on its way to the hasher.
 *
 * The rule used to live in RegisterController as `mb_strlen($password) < 12`.
 * That was fine while registration was the only way to set a password. Adding
 * the reset flow gave it a second entry point, and a rule in the delivery layer
 * is a rule the second entry point has to remember — the same shape of mistake
 * that left UserStatus::canAuthenticate() dead while DomainUserProvider carried
 * its own copy.
 *
 * Length is the only rule. Composition requirements push people towards
 * "Password1!" and buy nothing; length is what actually costs an attacker.
 *
 * Not Stringable, and with no toString: a plaintext password should be awkward
 * to interpolate into a log line by accident.
 */
final readonly class PlainPassword
{
    /**
     * NIST SP 800-63B puts the floor at 8 for a memorised secret. This is an
     * account that will hold a payment method and a bidding history, so 12.
     */
    public const int MIN_LENGTH = 12;

    /**
     * Symfony's hashers refuse anything longer, and refusing it here turns a
     * 500 from the adapter into a 422 the person can act on.
     */
    public const int MAX_LENGTH = 4096;

    private function __construct(
        #[SensitiveParameter]
        public string $value,
    ) {}

    public static function fromString(#[SensitiveParameter] string $value): self
    {
        // Counted in characters, not bytes: a 12-character passphrase in a
        // non-Latin script is not a short password, and strlen would say it is.
        $length = mb_strlen($value);

        if ($length < self::MIN_LENGTH) {
            throw new InvalidArgumentException('A password must be at least ' . self::MIN_LENGTH . ' characters long.');
        }

        if ($length > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A password must be at most ' . self::MAX_LENGTH . ' characters long.');
        }

        return new self($value);
    }
}
