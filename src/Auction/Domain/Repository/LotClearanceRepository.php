<?php

declare(strict_types=1);

namespace App\Auction\Domain\Repository;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;

interface LotClearanceRepository
{
    public function save(LotClearance $clearance): void;

    /**
     * Null means nothing has been heard about this lot at all — which, for
     * anyone asking whether it may be sold, is a no.
     *
     * Not called find(): Doctrine's own find() takes a lock mode and a
     * version, and a port that happened to share the name would be a port
     * shaped by the adapter underneath it.
     */
    public function forLot(LotId $lotId): ?LotClearance;
}
