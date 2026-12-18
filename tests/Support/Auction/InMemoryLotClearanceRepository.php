<?php

declare(strict_types=1);

namespace App\Tests\Support\Auction;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Repository\LotClearanceRepository;

final class InMemoryLotClearanceRepository implements LotClearanceRepository
{
    /** @var array<string, LotClearance> */
    private array $clearances = [];

    public function save(LotClearance $clearance): void
    {
        $this->clearances[$clearance->lotId()->value] = $clearance;
    }

    public function forLot(LotId $lotId): ?LotClearance
    {
        return $this->clearances[$lotId->value] ?? null;
    }
}
