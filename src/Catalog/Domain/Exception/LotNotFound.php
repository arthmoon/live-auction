<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Exception;

use App\Catalog\Domain\Model\LotId;
use RuntimeException;

/**
 * Also what a seller gets for a lot that exists and is not theirs.
 *
 * Telling them "forbidden" would confirm that the lot is real, which is a
 * question a competitor should not be able to ask by trying ids. Same
 * reasoning as the identical answers at sign-in (docs/adr/0007).
 */
final class LotNotFound extends RuntimeException
{
    public static function withId(LotId $id): self
    {
        return new self('No lot with id ' . $id->value . '.');
    }
}
