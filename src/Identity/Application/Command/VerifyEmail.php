<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use SensitiveParameter;

final readonly class VerifyEmail
{
    public function __construct(
        #[SensitiveParameter]
        public string $token,
    ) {}
}
