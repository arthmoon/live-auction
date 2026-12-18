<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\AuctionId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<AuctionId>
 */
final class AuctionIdType extends AbstractAggregateIdType
{
    public const string NAME = 'auction_id';

    protected function idClass(): string
    {
        return AuctionId::class;
    }
}
