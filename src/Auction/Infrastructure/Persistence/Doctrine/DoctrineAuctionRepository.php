<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine;

use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Repository\AuctionRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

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
}
