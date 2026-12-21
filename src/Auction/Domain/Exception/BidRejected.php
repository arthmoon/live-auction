<?php

declare(strict_types=1);

namespace App\Auction\Domain\Exception;

use App\Shared\Domain\Money\Money;
use DomainException;

/**
 * A bid that was not taken, and why, in words meant for the person who made
 * it. Nothing here is a secret: the minimum next bid is public, and so is
 * whether an auction is open.
 *
 * Separate from AuctionRejected, which is about the house running an auction.
 * These are the answers a bidder gets, and the HTTP layer gives them a status
 * of their own.
 */
final class BidRejected extends DomainException
{
    public static function notTakingBids(): self
    {
        return new self('This auction is not taking bids.');
    }

    /**
     * Shill bidding, stated as plainly as the rule: a seller bidding up their
     * own lot is the oldest way of cheating at an auction.
     */
    public static function sellerCannotBid(): self
    {
        return new self('A seller cannot bid on their own lot.');
    }

    public static function inAnotherCurrency(string $currency): self
    {
        return new self(\sprintf('Bids on this auction are made in %s.', $currency));
    }

    /**
     * Without proxy bidding, a leader raising their own bid only raises the
     * price they will pay, against nobody. Refused rather than silently
     * accepted: it is almost always a double click.
     */
    public static function alreadyLeading(): self
    {
        return new self('You are already the highest bidder.');
    }

    public static function belowMinimum(Money $minimum): self
    {
        return new self(\sprintf('The lowest bid this auction will take now is %s.', $minimum));
    }
}
