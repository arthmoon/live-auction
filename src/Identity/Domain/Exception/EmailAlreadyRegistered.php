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
        // Named argument so the exception code is not written at all. Nothing
        // reads it, and a literal 0 sitting there is a value no test can
        // meaningfully assert — it only exists to reach the third parameter.
        return new self(\sprintf('An account already exists for "%s".', $email->value), previous: $previous);
    }
}
