<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class ConfirmImageUpload
{
    public function __construct(
        public string $lotId,
        public string $imageId,
        public string $sellerId,
    ) {}
}
