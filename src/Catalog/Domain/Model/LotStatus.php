<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

enum LotStatus: string
{
    /** Being written. Only the seller sees it, and only the seller may change it. */
    case Draft = 'draft';

    /** Handed to a curator. Frozen while it waits — otherwise a review approves text nobody read. */
    case UnderReview = 'under_review';

    /** Approved, and from here on it is the auction's to schedule. */
    case Approved = 'approved';

    /** Sent back with a reason. Editable again, and resubmittable. */
    case Rejected = 'rejected';

    /** Taken out of the catalogue. Terminal: a withdrawn lot is re-listed as a new one. */
    case Withdrawn = 'withdrawn';

    public function isEditable(): bool
    {
        return self::Draft === $this || self::Rejected === $this;
    }

    public function canBeSubmitted(): bool
    {
        return $this->isEditable();
    }

    /**
     * Approved lots stay: withdrawing one that is already scheduled is a
     * decision for the auction, not for the catalogue, and this is the line
     * where that will be enforced through a port rather than silently allowed.
     */
    public function canBeWithdrawn(): bool
    {
        return self::Withdrawn !== $this;
    }
}
