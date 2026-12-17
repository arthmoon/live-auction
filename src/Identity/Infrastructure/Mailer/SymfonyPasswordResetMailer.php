<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mailer;

use App\Identity\Application\Port\PasswordResetMailer;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\OneTimeToken;
use SensitiveParameter;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email as MimeEmail;

final readonly class SymfonyPasswordResetMailer implements PasswordResetMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private string $frontendUrl,
        private string $sender,
    ) {}

    public function sendResetLink(Email $to, #[SensitiveParameter] OneTimeToken $token): void
    {
        $link = rtrim($this->frontendUrl, '/') . '/reset-password?token=' . rawurlencode($token->value);

        $message = (new MimeEmail())
            ->from($this->sender)
            ->to($to->value)
            ->subject('Reset your password')
            ->text(<<<TEXT
                Someone asked to reset the password for this address. If it was
                you, choose a new one here:

                {$link}

                The link is good for one hour and can be used once. If it was
                not you, nothing has changed and there is nothing to do — your
                current password still works, and whoever asked cannot read
                this message.
                TEXT);

        $this->mailer->send($message);
    }
}
