<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use SensitiveParameter;

final readonly class ResetPassword
{
    public function __construct(
        #[SensitiveParameter]
        public string $token,
        #[SensitiveParameter]
        public string $newPassword,
    ) {}
}
