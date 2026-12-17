<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Shared\Domain\Identity\AggregateId;

/**
 * Catalog's own name for a seller.
 *
 * It holds the same uuid as Identity's UserId and is deliberately a different
 * class: contexts do not share types (docs/adr/0001). The cost is one
 * conversion at the edge; the price of sharing would be that a change to what
 * a user is in Identity is a change to what a seller is here.
 */
final readonly class SellerId extends AggregateId {}
