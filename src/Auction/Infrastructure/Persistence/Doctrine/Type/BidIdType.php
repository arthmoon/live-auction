<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\BidId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<BidId>
 */
final class BidIdType extends AbstractAggregateIdType
{
    public const string NAME = 'auction_bid_id';

    protected function idClass(): string
    {
        return BidId::class;
    }
}
