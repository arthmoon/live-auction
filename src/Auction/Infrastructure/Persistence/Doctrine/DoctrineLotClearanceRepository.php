<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Repository\LotClearanceRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LotClearance>
 */
final class DoctrineLotClearanceRepository extends ServiceEntityRepository implements LotClearanceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LotClearance::class);
    }

    public function save(LotClearance $clearance): void
    {
        $em = $this->getEntityManager();
        $em->persist($clearance);
        $em->flush();
    }

    public function forLot(LotId $lotId): ?LotClearance
    {
        return $this->find($lotId);
    }
}
