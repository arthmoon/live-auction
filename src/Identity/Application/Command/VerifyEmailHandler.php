<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Domain\Exception\VerificationFailed;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Model\VerificationToken;
use App\Identity\Domain\Repository\EmailVerificationRepository;
use App\Identity\Domain\Repository\UserRepository;
use Psr\Clock\ClockInterface;

final readonly class VerifyEmailHandler
{
    public function __construct(
        private UserRepository $users,
        private EmailVerificationRepository $verifications,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws VerificationFailed
     */
    public function __invoke(VerifyEmail $command): UserId
    {
        $hash = VerificationToken::fromString($command->token)->hash();

        $verification = $this->verifications->findByTokenHash($hash)
            ?? throw VerificationFailed::noSuchToken();

        $now = $this->clock->now();

        // Consume before activating. If anything after this fails the
        // verification is still spent, which is the safe direction: a link that
        // was used once and did not work is a support ticket, a link that can
        // be replayed is an account takeover.
        $verification->consume($now);
        $this->verifications->save($verification);

        $user = $this->users->get($verification->userId());
        $user->confirmEmail($now);
        $this->users->save($user);

        return $user->id();
    }
}
