<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Catalog\Domain\Exception\ImageRefused;

/**
 * The image formats a lot may be photographed in.
 *
 * A closed list, not a check against the browser's Content-Type. Whatever a
 * client claims on the way in is a claim; what the validator finds in the
 * file's first bytes is the fact, and both are compared against this.
 */
enum ImageType: string
{
    case Jpeg = 'image/jpeg';

    case Png = 'image/png';

    case WebP = 'image/webp';

    /**
     * @throws ImageRefused
     */
    public static function fromContentType(string $contentType): self
    {
        // Lowercased and stripped of parameters: "image/jpeg; charset=binary"
        // is a thing browsers send, and it is the same type.
        $normalised = strtolower(trim(explode(';', $contentType)[0]));

        return self::tryFrom($normalised) ?? throw ImageRefused::unsupportedType($normalised);
    }

    public function extension(): string
    {
        return match ($this) {
            self::Jpeg => 'jpg',
            self::Png => 'png',
            self::WebP => 'webp',
        };
    }
}
