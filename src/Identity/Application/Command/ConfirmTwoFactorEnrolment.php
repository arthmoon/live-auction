<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use SensitiveParameter;

final readonly class ConfirmTwoFactorEnrolment
{
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $code,
    ) {}
}
