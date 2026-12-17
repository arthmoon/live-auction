<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Exception\PasswordResetFailed;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\PlainPassword;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\PasswordResetRepository;
use App\Identity\Domain\Repository\UserRepository;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class ResetPasswordHandler
{
    public function __construct(
        private UserRepository $users,
        private PasswordResetRepository $resets,
        private PasswordHasher $hasher,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws PasswordResetFailed
     * @throws InvalidArgumentException when the new password breaks the rules
     */
    public function __invoke(ResetPassword $command): UserId
    {
        // Validated before anything is spent. A password too short is the
        // person's own typo, and burning their only link over it would make
        // them ask for another one — so this is the single failure in the flow
        // that is allowed to be specific, and the only one that leaves the
        // token usable.
        $newPassword = PlainPassword::fromString($command->newPassword);

        // A token that cannot even be parsed is a token we do not have, and
        // must come back as the same failure as one we have never seen. Turning
        // it into its own error would let a caller probe the token format.
        try {
            $hash = OneTimeToken::fromString($command->token)->hash();
        } catch (InvalidArgumentException) {
            throw PasswordResetFailed::noSuchToken();
        }

        $reset = $this->resets->findByTokenHash($hash)
            ?? throw PasswordResetFailed::noSuchToken();

        $now = $this->clock->now();

        // Consume before changing anything. If what follows fails, the link is
        // still spent: a link that was used once and did not work is a support
        // ticket, a link that can be replayed is an account takeover.
        $reset->consume($now);
        $this->resets->save($reset);

        $user = $this->users->get($reset->userId());

        // Suspension can land between the request and the click.
        if (!$user->status()->canAuthenticate()) {
            throw PasswordResetFailed::accountCannotAuthenticate();
        }

        $user->changePassword($this->hasher->hash($newPassword), $now);
        $this->users->save($user);

        // Every other link in that mailbox dies with this one. Whoever else can
        // read the mailbox would otherwise still hold a working key, and the
        // person who just reset their password would have no way to know.
        $this->resets->consumeOutstandingFor($user->id(), $now);

        return $user->id();
    }
}
