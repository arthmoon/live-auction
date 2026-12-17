<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * Handled off the request, on the async transport: opening a ten-megabyte file
 * is not something a browser should wait for, and the seller has already been
 * told their upload was received.
 */
final readonly class ValidateLotImage
{
    public function __construct(public string $imageId) {}
}
