<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use InvalidArgumentException;
use SensitiveParameter;
use Stringable;

/**
 * A single-use secret that travels by mail: the email-verification link, the
 * password-reset link, and whatever comes next that works the same way.
 *
 * One class rather than one per flow, because the reasoning below is what makes
 * it safe and it should not have to be repeated — or, worse, be repeated with
 * one of the copies drifting.
 *
 * It exists in plaintext exactly once — at generation, long enough to be put
 * into a message — and is never stored. What goes to the database is its hash,
 * so that a leaked table does not hand over every pending account.
 *
 * Unlike a password this is 256 bits of randomness we chose ourselves, so a
 * fast hash is correct here. Running it through bcrypt would buy nothing
 * against brute force (there is nothing to guess) and would cost a password
 * hash's worth of CPU on every verification attempt — which is a denial of
 * service waiting to be found.
 */
final readonly class OneTimeToken implements Stringable
{
    private const int BYTES = 32;

    private function __construct(
        #[SensitiveParameter]
        public string $value,
    ) {}

    public static function generate(): self
    {
        return new self(rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '='));
    }

    public static function fromString(#[SensitiveParameter] string $value): self
    {
        if ('' === trim($value)) {
            throw new InvalidArgumentException('A one-time token must not be empty.');
        }

        return new self($value);
    }

    public function hash(): TokenHash
    {
        return TokenHash::of($this);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
