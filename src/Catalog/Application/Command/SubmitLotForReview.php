<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class SubmitLotForReview
{
    public function __construct(
        public string $lotId,
        /** Empty when a curator is acting: they are not the owner and do not have to be. */
        public string $sellerId = '',
    ) {}
}
