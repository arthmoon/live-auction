<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

/**
 * Self-service registration. It cannot produce anything but a bidder: sellers
 * are onboarded by hand against a signed agreement, so no field here carries a
 * role, and no input can ask for one.
 */
final readonly class RegisterUser
{
    public function __construct(
        public string $email,
        public string $plainPassword,
    ) {
    }
}
