<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

final readonly class StartAuction
{
    public function __construct(public string $auctionId) {}
}
