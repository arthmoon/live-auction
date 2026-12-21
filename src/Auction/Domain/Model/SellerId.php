<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Shared\Domain\Identity\AggregateId;

/**
 * Whoever is selling the lot, as this context needs to know them: only well
 * enough to refuse their bids on it.
 */
final readonly class SellerId extends AggregateId {}
