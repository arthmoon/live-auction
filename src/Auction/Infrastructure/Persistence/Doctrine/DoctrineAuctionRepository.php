<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\AuctionStatus;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Shared\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<Auction>
 */
final class DoctrineAuctionRepository extends ServiceEntityRepository implements AuctionRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Auction::class);
    }

    public function save(Auction $auction): void
    {
        $em = $this->getEntityManager();
        $em->persist($auction);
        $em->flush();
    }

    public function get(AuctionId $id): Auction
    {
        return $this->find($id) ?? throw AuctionNotFound::withId($id);
    }

    public function hasUnfinishedFor(LotId $lotId): bool
    {
        return 0 < (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.lotId = :lot')
            ->andWhere('a.status <> :closed')
            ->setParameter('lot', $lotId, 'auction_lot_id')
            ->setParameter('closed', AuctionStatus::Closed)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function overdueToStart(DateTimeImmutable $since, int $limit): array
    {
        /** @var list<Auction> $auctions */
        $auctions = $this->createQueryBuilder('a')
            ->where('a.status = :scheduled')
            ->andWhere('a.startsAt <= :since')
            ->setParameter('scheduled', AuctionStatus::Scheduled)
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->orderBy('a.startsAt', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $auctions;
    }

    public function overdueToClose(DateTimeImmutable $since, int $limit): array
    {
        /** @var list<Auction> $auctions */
        $auctions = $this->createQueryBuilder('a')
            ->where('a.status <> :closed')
            ->andWhere('a.endsAt <= :since')
            ->setParameter('closed', AuctionStatus::Closed)
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->orderBy('a.endsAt', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $auctions;
    }
}
