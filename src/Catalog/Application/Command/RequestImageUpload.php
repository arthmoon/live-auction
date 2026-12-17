<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class RequestImageUpload
{
    public function __construct(
        public string $lotId,
        public string $sellerId,
        /** What the browser says it is about to send. Checked again where the bytes land. */
        public string $contentType,
    ) {}
}
