<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

use App\Identity\Domain\Model\Email;
use DomainException;
use Throwable;

final class EmailAlreadyRegistered extends DomainException
{
    public static function for(Email $email, ?Throwable $previous = null): self
    {
        return new self(\sprintf('An account already exists for "%s".', $email->value), 0, $previous);
    }
}
