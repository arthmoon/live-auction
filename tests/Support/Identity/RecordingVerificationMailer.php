<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Application\Port\VerificationMailer;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\OneTimeToken;

final class RecordingVerificationMailer implements VerificationMailer
{
    /** @var list<array{to: Email, token: OneTimeToken}> */
    public array $sent = [];

    public function sendVerificationLink(Email $to, OneTimeToken $token): void
    {
        $this->sent[] = ['to' => $to, 'token' => $token];
    }

    public function lastToken(): ?OneTimeToken
    {
        $last = end($this->sent);

        return false === $last ? null : $last['token'];
    }
}
