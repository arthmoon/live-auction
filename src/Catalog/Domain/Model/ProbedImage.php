<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

/**
 * What was actually found in the bucket, as facts rather than as claims.
 *
 * Produced by infrastructure, because reading an image header needs a library;
 * judged by the aggregate, because what counts as acceptable is a decision
 * about the catalogue and not about GD.
 */
final readonly class ProbedImage
{
    public function __construct(
        public int $bytes,
        /** Null when the bytes do not decode as an image we know. */
        public ?ImageType $type,
        public int $width,
        public int $height,
    ) {}
}
