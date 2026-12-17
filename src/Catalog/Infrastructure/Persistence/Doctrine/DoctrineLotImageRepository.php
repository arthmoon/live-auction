<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Repository\LotImageRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<LotImage>
 */
final class DoctrineLotImageRepository extends ServiceEntityRepository implements LotImageRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LotImage::class);
    }

    public function save(LotImage $image): void
    {
        $em = $this->getEntityManager();
        $em->persist($image);
        $em->flush();
    }

    /**
     * Named findById rather than find: Doctrine's own find() takes a lock mode
     * and a version, and a port that happened to share the name would be a
     * port shaped by the adapter underneath it.
     */
    public function findById(LotImageId $id): ?LotImage
    {
        return $this->find($id);
    }

    public function countFor(LotId $lotId): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.lotId = :lot')
            // Refused images do not hold a slot: the object is gone and the
            // row only survives as the record of why.
            ->andWhere('i.status != :refused')
            ->setParameter('lot', $lotId, 'catalog_lot_id')
            ->setParameter('refused', 'refused')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findForLot(LotId $lotId): array
    {
        /** @var list<LotImage> $images */
        $images = $this->createQueryBuilder('i')
            ->where('i.lotId = :lot')
            ->setParameter('lot', $lotId, 'catalog_lot_id')
            ->orderBy('i.position', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $images;
    }
}
