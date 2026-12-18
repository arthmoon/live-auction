<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\LotId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * Not Catalog's type of the same shape. The two contexts never share a class,
 * and a lot id read into an auction has to come back as this context's type
 * or the separation is only in the folder names.
 *
 * @extends AbstractAggregateIdType<LotId>
 */
final class AuctionLotIdType extends AbstractAggregateIdType
{
    public const string NAME = 'auction_lot_id';

    protected function idClass(): string
    {
        return LotId::class;
    }
}
