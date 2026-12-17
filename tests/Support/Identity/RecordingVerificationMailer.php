<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Application\Port\VerificationMailer;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\VerificationToken;

final class RecordingVerificationMailer implements VerificationMailer
{
    /** @var list<array{to: Email, token: VerificationToken}> */
    public array $sent = [];

    public function sendVerificationLink(Email $to, VerificationToken $token): void
    {
        $this->sent[] = ['to' => $to, 'token' => $token];
    }

    public function lastToken(): ?VerificationToken
    {
        $last = end($this->sent);

        return false === $last ? null : $last['token'];
    }
}
