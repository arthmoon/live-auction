<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\PasswordResetMailer;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\PasswordResetId;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\PasswordResetRepository;
use App\Identity\Domain\Repository\UserRepository;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Returns nothing, ever, and throws nothing the caller can tell apart.
 *
 * Every branch below that ends in `return` is a branch where the honest answer
 * would name an address: whether it is registered, or whether its account has
 * been suspended. The endpoint answers 202 to all of them.
 */
final readonly class RequestPasswordResetHandler
{
    public function __construct(
        private UserRepository $users,
        private PasswordResetRepository $resets,
        private PasswordResetMailer $mailer,
        private ClockInterface $clock,
    ) {}

    public function __invoke(RequestPasswordReset $command): void
    {
        try {
            $email = Email::fromString($command->email);
        } catch (InvalidArgumentException) {
            // A malformed address cannot belong to anyone, so there is nothing
            // to send and nothing to say. Rejecting it loudly here would make
            // the endpoint answer differently for "not an address" and "an
            // address with no account", which is the beginning of an oracle.
            return;
        }

        $user = $this->users->findByEmail($email);

        if (!$user instanceof User) {
            return;
        }

        // A suspended account must not be reachable by mail it can trigger
        // itself, and getting a new password would not let it in anyway.
        //
        // Pending is allowed through: someone who registered, never confirmed,
        // and forgot the password has no other way back. The link sets the
        // password and nothing else — confirming the address stays a separate
        // proof, so that changing one flow cannot quietly change the other.
        if (!$user->status()->canAuthenticate()) {
            return;
        }

        $now = $this->clock->now();

        $this->resets->consumeOutstandingFor($user->id(), $now);

        $token = OneTimeToken::generate();

        $this->resets->save(PasswordReset::issue(
            PasswordResetId::generate(),
            $user->id(),
            $token,
            $now,
        ));

        // Same caveat as the verification mail: this reaches outside the
        // transaction, and week 6 moves it behind the outbox.
        $this->mailer->sendResetLink($user->email(), $token);
    }
}
