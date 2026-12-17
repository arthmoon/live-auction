<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Exception;

use App\Catalog\Domain\Model\CategorySlug;
use DomainException;

/**
 * Slugs are globally unique, so this is not about a clash between siblings but
 * about two categories wanting the same address.
 *
 * Unlike the registration conflict in Identity, naming the value here is fine:
 * a catalogue is public, and which slugs are taken is not a secret anyone is
 * keeping.
 */
final class SlugAlreadyTaken extends DomainException
{
    public static function for(CategorySlug $slug): self
    {
        return new self(\sprintf('The slug "%s" is already in use.', $slug->value));
    }
}
