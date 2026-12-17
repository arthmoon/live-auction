<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Exception;

use DomainException;

final class ImageRefused extends DomainException
{
    public static function unsupportedType(string $contentType): self
    {
        return new self(\sprintf('"%s" is not a format a lot may be photographed in.', $contentType));
    }

    public static function tooMany(int $limit): self
    {
        return new self(\sprintf('A lot may carry at most %d images.', $limit));
    }

    public static function alreadySettled(): self
    {
        return new self('This image has already been checked.');
    }
}
