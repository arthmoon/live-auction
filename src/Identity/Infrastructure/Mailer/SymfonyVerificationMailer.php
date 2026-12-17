<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mailer;

use App\Identity\Application\Port\VerificationMailer;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\VerificationToken;
use SensitiveParameter;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email as MimeEmail;

final readonly class SymfonyVerificationMailer implements VerificationMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private string $frontendUrl,
        private string $sender,
    ) {}

    public function sendVerificationLink(Email $to, #[SensitiveParameter] VerificationToken $token): void
    {
        // The link points at the frontend, which then POSTs the token back.
        // A GET that activates an account is followed by every mail client's
        // link prefetcher, and the person never sees the page that did it.
        $link = rtrim($this->frontendUrl, '/') . '/verify?token=' . rawurlencode($token->value);

        $message = (new MimeEmail())
            ->from($this->sender)
            ->to($to->value)
            ->subject('Confirm your email address')
            ->text(<<<TEXT
                Confirm your address to start bidding:

                {$link}

                The link is good for 24 hours and can be used once. If you did
                not create an account, ignore this message — nothing happens
                until the link is followed.
                TEXT);

        $this->mailer->send($message);
    }
}
