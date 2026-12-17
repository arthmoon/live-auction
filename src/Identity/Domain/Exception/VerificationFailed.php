<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

use DomainException;

/**
 * One exception for every way verification can fail: unknown token, expired
 * token, token already used.
 *
 * Distinguishing them would tell whoever is guessing which guesses are close —
 * "expired" confirms the token existed. The same reasoning as the identical
 * answers at sign-in (docs/adr/0007).
 *
 * The named constructors are not for callers to catch separately; they exist so
 * the reason is in the message, which goes to the log and not to the response.
 */
final class VerificationFailed extends DomainException
{
    public static function noSuchToken(): self
    {
        return new self('No verification matches this token.');
    }

    public static function expired(): self
    {
        return new self('This verification has expired.');
    }

    public static function alreadyUsed(): self
    {
        return new self('This verification has already been used.');
    }
}
