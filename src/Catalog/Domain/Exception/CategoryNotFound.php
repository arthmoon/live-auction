<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Exception;

use App\Catalog\Domain\Model\CategoryId;
use RuntimeException;

final class CategoryNotFound extends RuntimeException
{
    public static function withId(CategoryId $id): self
    {
        return new self('No category with id ' . $id->value . '.');
    }
}
