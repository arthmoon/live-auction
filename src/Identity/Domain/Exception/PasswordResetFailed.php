<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

use DomainException;

/**
 * One exception for every way a reset can fail: unknown token, expired token,
 * token already spent, account suspended since the link was sent.
 *
 * Same reasoning as VerificationFailed and as the identical answers at sign-in
 * (docs/adr/0007) — with more at stake, because this link sets a credential
 * rather than proving one. "Expired" would confirm the token existed; "account
 * suspended" would confirm the address has an account and name its state.
 *
 * The named constructors put the reason in the message, which reaches the log
 * and not the response.
 */
final class PasswordResetFailed extends DomainException
{
    public static function noSuchToken(): self
    {
        return new self('No password reset matches this token.');
    }

    public static function expired(): self
    {
        return new self('This password reset has expired.');
    }

    public static function alreadyUsed(): self
    {
        return new self('This password reset has already been used.');
    }

    public static function accountCannotAuthenticate(): self
    {
        return new self('This account was suspended after the reset was requested.');
    }
}
