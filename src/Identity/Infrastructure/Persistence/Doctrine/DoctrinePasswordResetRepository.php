<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine;

use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\PasswordResetRepository;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PasswordReset>
 */
final class DoctrinePasswordResetRepository extends ServiceEntityRepository implements PasswordResetRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PasswordReset::class);
    }

    public function save(PasswordReset $reset): void
    {
        $em = $this->getEntityManager();
        $em->persist($reset);
        $em->flush();
    }

    public function findByTokenHash(TokenHash $hash): ?PasswordReset
    {
        return $this->findOneBy(['tokenHash' => $hash]);
    }

    /**
     * Precondition: no *unspent* PasswordReset of this user is in the identity
     * map.
     *
     * A DQL UPDATE goes straight to the database and leaves loaded objects
     * alone, so an unspent one already in memory would keep reporting itself as
     * unspent. ORM 3 removed clear()'s per-class argument, and clearing the
     * whole manager here would detach everything else in flight — including the
     * User whose password was just changed.
     *
     * Both callers honour it: the request handler loads no resets at all, and
     * the reset handler holds exactly one, already consumed and flushed before
     * this runs. The WHERE clause skips it for that reason.
     */
    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE ' . PasswordReset::class . ' r
             SET r.consumedAt = :at
             WHERE r.userId = :userId AND r.consumedAt IS NULL AND r.expiresAt > :at',
        )
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->setParameter('userId', $userId, 'identity_user_id')
            ->execute();
    }
}
