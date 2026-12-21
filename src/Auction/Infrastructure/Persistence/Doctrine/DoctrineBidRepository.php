<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine;

use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\Bid;
use App\Auction\Domain\Repository\BidRepository;
use App\Auction\Infrastructure\Persistence\Doctrine\Type\AuctionIdType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<Bid>
 */
final class DoctrineBidRepository extends ServiceEntityRepository implements BidRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Bid::class);
    }

    /**
     * persist() and nothing more — see the interface. The flush that writes
     * the auction writes this.
     */
    public function add(Bid $bid): void
    {
        $this->getEntityManager()->persist($bid);
    }

    public function forAuction(AuctionId $auctionId): array
    {
        /** @var list<Bid> $bids */
        $bids = $this->createQueryBuilder('b')
            ->where('b.auctionId = :auction')
            ->setParameter('auction', $auctionId, AuctionIdType::NAME)
            ->orderBy('b.sequence', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $bids;
    }
}
