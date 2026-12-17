<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\VerificationMailer;
use App\Identity\Domain\Model\EmailVerification;
use App\Identity\Domain\Model\EmailVerificationId;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Model\UserStatus;
use App\Identity\Domain\Model\VerificationToken;
use App\Identity\Domain\Repository\EmailVerificationRepository;
use App\Identity\Domain\Repository\UserRepository;
use Psr\Clock\ClockInterface;

final readonly class RequestEmailVerificationHandler
{
    public function __construct(
        private UserRepository $users,
        private EmailVerificationRepository $verifications,
        private VerificationMailer $mailer,
        private ClockInterface $clock,
    ) {}

    public function __invoke(RequestEmailVerification $command): void
    {
        $user = $this->users->get(UserId::fromString($command->userId));

        // Already proven, or shut out: in both cases there is nothing to send,
        // and sending anyway would let a suspended account be used to deliver
        // mail to an address of someone else's choosing.
        if (UserStatus::Pending !== $user->status()) {
            return;
        }

        $now = $this->clock->now();

        $this->verifications->consumeOutstandingFor($user->id(), $now);

        $token = VerificationToken::generate();

        $this->verifications->save(EmailVerification::issue(
            EmailVerificationId::generate(),
            $user->id(),
            $token,
            $now,
        ));

        // Sent from inside the handler for now. This is the one place in the
        // slice that reaches outside the transaction: if the mail provider is
        // slow the request waits, and if the transaction rolls back after this
        // line the link is already gone. Week 6 moves it behind the outbox,
        // where "we decided to send" and "we sent" stop being the same moment.
        $this->mailer->sendVerificationLink($user->email(), $token);
    }
}
