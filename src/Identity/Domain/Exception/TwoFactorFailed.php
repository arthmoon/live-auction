<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

use DomainException;

/**
 * Every way a second factor can fail to satisfy us, carrying how much of the
 * reason may be told.
 *
 * Unlike VerificationFailed, this is not about hiding whether an account
 * exists — by the time any of this runs we know whose account it is. It is
 * about the clock: a failure that distinguishes "wrong code" from "that code
 * has already been used" hands someone replaying captured codes the width of
 * the window and their position in it.
 *
 * The exact message is still in getMessage(), which reaches the log.
 */
final class TwoFactorFailed extends DomainException
{
    private function __construct(string $message, public readonly TwoFactorFailure $failure)
    {
        parent::__construct($message);
    }

    public static function badCode(): self
    {
        return new self('The code does not match.', TwoFactorFailure::Code);
    }

    public static function codeAlreadyUsed(): self
    {
        return new self('That code has already been accepted once.', TwoFactorFailure::Code);
    }

    public static function outsideWindow(): self
    {
        return new self('The code is outside the accepted time window.', TwoFactorFailure::Code);
    }

    public static function noSuchRecoveryCode(): self
    {
        return new self('No unused recovery code matches.', TwoFactorFailure::Code);
    }

    public static function notEnrolled(): self
    {
        return new self('This account has no second factor.', TwoFactorFailure::State);
    }

    public static function notConfirmed(): self
    {
        return new self('This second factor has not been confirmed yet.', TwoFactorFailure::State);
    }

    public static function alreadyConfirmed(): self
    {
        return new self('This second factor is already confirmed.', TwoFactorFailure::State);
    }

    public static function requiredByRole(): self
    {
        return new self('This role may not switch its second factor off.', TwoFactorFailure::Policy);
    }

    /**
     * Unknown, expired and already spent, in one answer. The three are
     * indistinguishable on purpose: a caller able to tell them apart could
     * probe which challenges exist and how long they live.
     */
    public static function challengeSpent(): self
    {
        return new self('This sign-in attempt is no longer valid. Start again.', TwoFactorFailure::State);
    }

    public static function accountCannotAuthenticate(): self
    {
        return new self('This account was suspended during sign-in.', TwoFactorFailure::State);
    }

    public static function lockedOut(): self
    {
        return new self('Too many wrong codes. Try again later.', TwoFactorFailure::Throttled);
    }
}
