<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Shared\Domain\Identity\AggregateId;

/**
 * The lot this auction sells.
 *
 * Deliberately not Catalog's LotId, which this context may not import. The
 * same string travels between them inside an integration event, and each side
 * gives it the type that means something where it lives.
 */
final readonly class LotId extends AggregateId {}
