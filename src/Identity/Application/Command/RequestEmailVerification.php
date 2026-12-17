<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

/**
 * Issue a fresh verification and send it. Used on registration, and again when
 * someone asks for another link.
 */
final readonly class RequestEmailVerification
{
    public function __construct(public string $userId) {}
}
