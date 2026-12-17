<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use DateTimeImmutable;

/**
 * Permission to write one object into our bucket, for a few minutes.
 *
 * Carries the headers the browser must send, because the signature covers
 * them: a presigned PUT signed for image/jpeg and sent with something else is
 * rejected by the store rather than by us. That is the point — the check
 * happens where the bytes land, not where we hope they land.
 */
final readonly class UploadTicket
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $url,
        public array $headers,
        public DateTimeImmutable $expiresAt,
        public int $maxBytes,
    ) {}
}
