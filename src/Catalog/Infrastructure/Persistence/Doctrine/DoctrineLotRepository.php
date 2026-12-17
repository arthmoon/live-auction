<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotStatus;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<Lot>
 */
final class DoctrineLotRepository extends ServiceEntityRepository implements LotRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Lot::class);
    }

    public function save(Lot $lot): void
    {
        $em = $this->getEntityManager();
        $em->persist($lot);
        $em->flush();
    }

    public function get(LotId $id): Lot
    {
        return $this->find($id) ?? throw LotNotFound::withId($id);
    }

    public function hasAnyIn(CategoryId $categoryId): bool
    {
        return 0 < (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.categoryId = :category')
            ->setParameter('category', $categoryId, 'catalog_category_id')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findForSeller(SellerId $sellerId): array
    {
        /** @var list<Lot> $lots */
        $lots = $this->createQueryBuilder('l')
            ->where('l.sellerId = :seller')
            ->setParameter('seller', $sellerId, 'catalog_seller_id')
            ->orderBy('l.createdAt', SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $lots;
    }

    public function findAwaitingReview(): array
    {
        /** @var list<Lot> $lots */
        $lots = $this->createQueryBuilder('l')
            ->where('l.status = :status')
            ->setParameter('status', LotStatus::UnderReview->value)
            // Oldest first: the lot that has waited longest is the one a
            // seller is wondering about.
            ->orderBy('l.submittedAt', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $lots;
    }
}
