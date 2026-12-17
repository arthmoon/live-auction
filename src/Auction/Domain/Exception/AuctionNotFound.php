<?php

declare(strict_types=1);

namespace App\Auction\Domain\Exception;

use App\Auction\Domain\Model\AuctionId;
use RuntimeException;

final class AuctionNotFound extends RuntimeException
{
    public static function withId(AuctionId $id): self
    {
        return new self(\sprintf('No auction %s.', $id->value));
    }
}
