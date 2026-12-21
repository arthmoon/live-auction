<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Shared\Domain\Identity\AggregateId;

/**
 * An account taking part in an auction. The same uuid Identity knows the
 * account by, under the name it has here — as SellerId is the same uuid under
 * the name it has when the account is selling.
 */
final readonly class BidderId extends AggregateId
{
    /**
     * The one place the two names are compared. They are different types on
     * purpose, so `equals()` refuses to call them the same; but whether the
     * person bidding is the person selling is exactly the question of
     * whether they are.
     */
    public function isSeller(SellerId $seller): bool
    {
        return $this->value === $seller->value;
    }
}
