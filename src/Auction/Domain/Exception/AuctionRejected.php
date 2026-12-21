<?php

declare(strict_types=1);

namespace App\Auction\Domain\Exception;

use App\Auction\Domain\Model\AuctionStatus;
use DomainException;

/**
 * Something was asked of an auction that its state or its schedule forbids.
 *
 * Note what is *not* here: closing something already closed, and closing
 * something whose end has moved. Both arrive as ordinary consequences of
 * at-least-once delivery, and an exception would turn a working mechanism
 * into noise in the error log.
 */
final class AuctionRejected extends DomainException
{
    public static function startsInThePast(): self
    {
        return new self('An auction cannot be scheduled to have already begun.');
    }

    public static function tooShort(int $minimumSeconds): self
    {
        return new self(\sprintf('An auction shorter than %d seconds is not an auction.', $minimumSeconds));
    }

    public static function tooLong(int $maximumSeconds): self
    {
        return new self(\sprintf('An auction cannot run for longer than %d seconds.', $maximumSeconds));
    }

    public static function notYetDueToStart(): self
    {
        return new self('This auction is not due to start yet.');
    }

    public static function notLive(AuctionStatus $status): self
    {
        return new self(\sprintf('An auction that is %s is not taking bids.', $status->value));
    }

    public static function alreadyOver(): self
    {
        return new self('This auction has already run out of time.');
    }

    public static function lotNotCleared(): self
    {
        return new self('Only a lot a curator has approved, and that has not been withdrawn since, can be put up for sale.');
    }

    public static function lotAlreadyOnSale(): self
    {
        return new self('This lot already has an auction that has not finished.');
    }

    public static function incrementNotPositive(): self
    {
        return new self('A bid increment has to be more than nothing, or bidding never has to go anywhere.');
    }

    public static function incrementInAnotherCurrency(): self
    {
        return new self('A bid increment is set in the currency the lot is sold in.');
    }

    public static function softCloseNotPositive(): self
    {
        return new self('A soft-close window and extension must both be more than nothing.');
    }
}
