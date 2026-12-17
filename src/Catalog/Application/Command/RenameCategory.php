<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class RenameCategory
{
    public function __construct(
        public string $categoryId,
        public string $name,
    ) {}
}
