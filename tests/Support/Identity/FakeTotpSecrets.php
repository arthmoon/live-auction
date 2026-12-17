<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Application\Port\NewTotpSecret;
use App\Identity\Application\Port\TotpSecrets;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\SealedSecret;

/**
 * A stand-in with an authenticator anyone can run in their head: the code for
 * a step is that step's last six digits.
 *
 * The real adapter is covered by its own test against the RFCs' vectors. What
 * the handlers need from it is only that a code maps to a step, and faking that
 * keeps the flow tests about the flow instead of about HMAC.
 */
final class FakeTotpSecrets implements TotpSecrets
{
    public function create(Email $account): NewTotpSecret
    {
        return new NewTotpSecret(
            SealedSecret::fromString('sealed-for-' . $account->value),
            'otpauth://totp/Test:' . $account->value . '?secret=AAAA',
            'AAAA',
        );
    }

    public function matchingStep(SealedSecret $secret, string $code, int $currentStep, int $window): ?int
    {
        for ($step = $currentStep - $window; $step <= $currentStep + $window; ++$step) {
            if (hash_equals(self::codeFor($step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function codeFor(int $step): string
    {
        return str_pad((string) ($step % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
