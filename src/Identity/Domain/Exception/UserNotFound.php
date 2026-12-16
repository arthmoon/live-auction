<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\UserId;
use RuntimeException;

final class UserNotFound extends RuntimeException
{
    public static function withId(UserId $id): self
    {
        return new self(\sprintf('No user with id "%s".', $id->value));
    }

    public static function withEmail(Email $email): self
    {
        return new self(\sprintf('No user with email "%s".', $email->value));
    }
}
