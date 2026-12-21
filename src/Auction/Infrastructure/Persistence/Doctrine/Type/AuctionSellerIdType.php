<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\SellerId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<SellerId>
 */
final class AuctionSellerIdType extends AbstractAggregateIdType
{
    public const string NAME = 'auction_seller_id';

    protected function idClass(): string
    {
        return SellerId::class;
    }
}
