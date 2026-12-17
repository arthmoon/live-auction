<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\VerificationToken;
use SensitiveParameter;

/**
 * Sending is infrastructure: a transport, a template, a retry policy, a
 * provider that will be swapped. The application only knows that a token has
 * to reach an address.
 */
interface VerificationMailer
{
    public function sendVerificationLink(
        Email $to,
        #[SensitiveParameter]
        VerificationToken $token,
    ): void;
}
