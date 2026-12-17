<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Model\SealedSecret;
use SensitiveParameter;

/**
 * What enrolment needs and what it must never store: the sealed secret for the
 * database, and the one-time view of the same thing for the person's phone.
 */
final readonly class NewTotpSecret
{
    public function __construct(
        public SealedSecret $sealed,
        /** The otpauth:// URI a QR code is drawn from. Carries the secret in plaintext. */
        #[SensitiveParameter]
        public string $provisioningUri,
        /** The same secret in base32, for typing in by hand when a camera is not an option. */
        #[SensitiveParameter]
        public string $sharedSecret,
    ) {}
}
