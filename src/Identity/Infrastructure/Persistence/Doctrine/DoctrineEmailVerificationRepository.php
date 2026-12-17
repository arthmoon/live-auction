<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine;

use App\Identity\Domain\Model\EmailVerification;
use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\EmailVerificationRepository;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EmailVerification>
 */
final class DoctrineEmailVerificationRepository extends ServiceEntityRepository implements EmailVerificationRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EmailVerification::class);
    }

    public function save(EmailVerification $verification): void
    {
        $em = $this->getEntityManager();
        $em->persist($verification);
        $em->flush();
    }

    public function findByTokenHash(TokenHash $hash): ?EmailVerification
    {
        return $this->findOneBy(['tokenHash' => $hash]);
    }

    /**
     * Precondition: no EmailVerification of this user has been loaded earlier
     * in the same request.
     *
     * A DQL UPDATE goes straight to the database and does not touch the
     * identity map, so anything already loaded would keep reporting itself as
     * unspent. ORM 3 removed clear()'s per-class argument, and clearing the
     * whole manager here would detach everything else in flight — including the
     * User this is being issued for. The precondition is cheaper than the cure,
     * and the one caller honours it.
     */
    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void
    {
        // A single UPDATE rather than loading the rows and consuming each: the
        // aggregates are not needed, and the race this closes is narrower when
        // the database does the filtering.
        $this->getEntityManager()->createQuery(
            'UPDATE ' . EmailVerification::class . ' v
             SET v.consumedAt = :at
             WHERE v.userId = :userId AND v.consumedAt IS NULL AND v.expiresAt > :at',
        )
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->setParameter('userId', $userId, 'identity_user_id')
            ->execute();
    }
}
