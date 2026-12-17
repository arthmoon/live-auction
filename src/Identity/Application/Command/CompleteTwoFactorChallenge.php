<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use SensitiveParameter;

final readonly class CompleteTwoFactorChallenge
{
    public function __construct(
        #[SensitiveParameter]
        public string $challenge,
        #[SensitiveParameter]
        public string $code = '',
        /** Takes precedence when both arrive: someone sending a recovery code has lost the phone that makes the other one. */
        #[SensitiveParameter]
        public string $recoveryCode = '',
    ) {}
}
