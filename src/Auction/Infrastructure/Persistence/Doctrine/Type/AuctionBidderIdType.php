<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\BidderId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<BidderId>
 */
final class AuctionBidderIdType extends AbstractAggregateIdType
{
    public const string NAME = 'auction_bidder_id';

    protected function idClass(): string
    {
        return BidderId::class;
    }
}
