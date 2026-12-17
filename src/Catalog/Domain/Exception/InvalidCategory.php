<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Exception;

use DomainException;

final class InvalidCategory extends DomainException
{
    public static function tooDeep(int $maxDepth): self
    {
        return new self(\sprintf('A category may be nested at most %d levels below the top.', $maxDepth));
    }

    public static function cannotBeItsOwnParent(): self
    {
        return new self('A category cannot be moved under itself.');
    }
}
