<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Totp;

use App\Identity\Application\Port\NewTotpSecret;
use App\Identity\Application\Port\TotpSecrets;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\SealedSecret;
use App\Identity\Domain\Model\TwoFactor;
use RuntimeException;
use SensitiveParameter;

/**
 * RFC 6238 over RFC 4226, plus the key that keeps the secrets sealed.
 *
 * The algorithm itself is in Totp, where it can be run against the RFCs'
 * published test vectors without a key or a database in the way. What is left
 * here is the part that needs the key: making a secret, describing it to an
 * authenticator, and searching the window for a code.
 *
 * The seal is AES-256-GCM: authenticated, so a tampered row fails to open
 * rather than opening into something else. AES rather than libsodium only
 * because ext-openssl is already a hard requirement here and ext-sodium is not.
 */
final readonly class Rfc6238TotpSecrets implements TotpSecrets
{
    private const string CIPHER = 'aes-256-gcm';

    private const int IV_BYTES = 12;

    private const int TAG_BYTES = 16;

    /** 160 bits, the smallest RFC 4226 allows for HMAC-SHA1. */
    private const int SECRET_BYTES = 20;

    private string $key;

    public function __construct(
        #[SensitiveParameter]
        string $base64Key,
        private string $issuer,
    ) {
        $key = base64_decode($base64Key, true);

        if (false === $key || 32 !== \strlen($key)) {
            throw new RuntimeException('TOTP_SECRET_KEY must be 32 bytes, base64-encoded.');
        }

        $this->key = $key;
    }

    public function create(Email $account): NewTotpSecret
    {
        $secret = random_bytes(self::SECRET_BYTES);
        $shared = rtrim(Base32::encode($secret), '=');

        // Spelled out rather than left to defaults: an app that assumes
        // something else produces codes we will never accept, and the person
        // will think their phone is broken.
        $uri = \sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($this->issuer),
            rawurlencode($account->value),
            $shared,
            rawurlencode($this->issuer),
            TwoFactor::DIGITS,
            TwoFactor::STEP_SECONDS,
        );

        return new NewTotpSecret(SealedSecret::fromString($this->seal($secret)), $uri, $shared);
    }

    public function matchingStep(SealedSecret $secret, string $code, int $currentStep, int $window): ?int
    {
        $raw = $this->unseal($secret);

        for ($step = $currentStep - $window; $step <= $currentStep + $window; ++$step) {
            if (hash_equals(Totp::codeAt($raw, $step, TwoFactor::DIGITS), $code)) {
                return $step;
            }
        }

        return null;
    }

    private function seal(#[SensitiveParameter] string $plaintext): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);

        if (false === $ciphertext) {
            throw new RuntimeException('Could not seal the TOTP secret.');
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    private function unseal(SealedSecret $secret): string
    {
        $raw = base64_decode($secret->value, true);

        if (false === $raw || \strlen($raw) <= self::IV_BYTES + self::TAG_BYTES) {
            throw new RuntimeException('The stored TOTP secret is not a sealed secret.');
        }

        $plaintext = openssl_decrypt(
            substr($raw, self::IV_BYTES + self::TAG_BYTES),
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, self::IV_BYTES),
            substr($raw, self::IV_BYTES, self::TAG_BYTES),
        );

        if (false === $plaintext) {
            // GCM authenticates, so this is not "the wrong bytes came out" but
            // "these bytes were not sealed with this key" — a rotated key, or a
            // row someone edited.
            throw new RuntimeException('The stored TOTP secret does not open with this key.');
        }

        return $plaintext;
    }
}
