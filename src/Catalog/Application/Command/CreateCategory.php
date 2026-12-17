<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class CreateCategory
{
    public function __construct(
        public string $name,
        /** Empty for a top-level category. */
        public string $parentId = '',
        /** Empty to derive one from the name. */
        public string $slug = '',
    ) {}
}
