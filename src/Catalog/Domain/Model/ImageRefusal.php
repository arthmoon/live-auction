<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

/**
 * Why a photograph was not accepted. Kept on the row and shown to the seller:
 * a refusal they cannot act on is a refusal that comes back unchanged.
 */
enum ImageRefusal: string
{
    /** The link was handed out and nothing was ever uploaded. */
    case Missing = 'missing';

    case TooLarge = 'too_large';

    /** A thumbnail is not a photograph of a lot somebody will bid on. */
    case TooSmall = 'too_small';

    /** The bytes do not decode as an image at all. */
    case NotAnImage = 'not_an_image';

    /** They decode, as something other than what the upload claimed. */
    case TypeMismatch = 'type_mismatch';

    public function explain(): string
    {
        return match ($this) {
            self::Missing => 'Nothing was uploaded before the link expired.',
            self::TooLarge => 'The file is larger than ten megabytes.',
            self::TooSmall => 'The image is smaller than 600 pixels on a side.',
            self::NotAnImage => 'The file is not an image.',
            self::TypeMismatch => 'The file is not the format the upload said it was.',
        };
    }
}
