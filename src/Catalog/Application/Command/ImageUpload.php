<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\UploadTicket;

final readonly class ImageUpload
{
    public function __construct(
        public string $imageId,
        public UploadTicket $ticket,
    ) {}
}
