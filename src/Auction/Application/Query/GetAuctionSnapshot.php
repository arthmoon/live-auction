<?php

declare(strict_types=1);

namespace App\Auction\Application\Query;

final readonly class GetAuctionSnapshot
{
    public function __construct(public string $auctionId) {}
}
