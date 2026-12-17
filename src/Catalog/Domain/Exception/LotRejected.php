<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Exception;

use App\Catalog\Domain\Model\LotStatus;
use DomainException;

/**
 * Something was asked of a lot that its current state does not allow.
 *
 * The message names the state, because every caller here is the seller who
 * owns the lot or the curator reviewing it. Nobody is being kept in the dark;
 * they are being told why the button did nothing.
 */
final class LotRejected extends DomainException
{
    public static function cannotEdit(LotStatus $status): self
    {
        return new self(\sprintf('A lot that is %s can no longer be edited.', $status->value));
    }

    public static function cannotSubmit(LotStatus $status): self
    {
        return new self(\sprintf('A lot that is %s cannot be submitted for review.', $status->value));
    }

    public static function notUnderReview(LotStatus $status): self
    {
        return new self(\sprintf('A lot that is %s is not waiting for a decision.', $status->value));
    }

    public static function alreadyWithdrawn(): self
    {
        return new self('This lot has already been withdrawn.');
    }

    public static function reserveBelowStart(): self
    {
        return new self('A reserve price below the starting price would never be reached from below.');
    }

    public static function priceNotPositive(): self
    {
        return new self('A starting price must be more than nothing.');
    }

    public static function categoryHasChildren(): self
    {
        return new self('A lot belongs in a category that has no sub-categories of its own.');
    }

    public static function rejectionNeedsAReason(): self
    {
        return new self('A rejection without a reason is a rejection the seller cannot act on.');
    }
}
