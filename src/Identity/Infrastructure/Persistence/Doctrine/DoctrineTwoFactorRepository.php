<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine;

use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TwoFactor>
 */
final class DoctrineTwoFactorRepository extends ServiceEntityRepository implements TwoFactorRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactor::class);
    }

    public function save(TwoFactor $twoFactor): void
    {
        $em = $this->getEntityManager();
        $em->persist($twoFactor);
        $em->flush();
    }

    public function findForUser(UserId $userId): ?TwoFactor
    {
        return $this->findOneBy(['userId' => $userId]);
    }

    public function remove(TwoFactor $twoFactor): void
    {
        $em = $this->getEntityManager();
        $em->remove($twoFactor);
        $em->flush();
    }
}
