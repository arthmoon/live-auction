<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\OneTimeToken;
use SensitiveParameter;

/**
 * Separate port from VerificationMailer rather than a second method on it.
 *
 * They send different things for different reasons, and a handler that needs
 * one has no business being able to call the other. Splitting them also keeps
 * each test double to the one method its test cares about.
 */
interface PasswordResetMailer
{
    public function sendResetLink(
        Email $to,
        #[SensitiveParameter]
        OneTimeToken $token,
    ): void;
}
