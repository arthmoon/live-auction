<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine;

use App\Identity\Domain\Model\TokenHash;
use App\Identity\Domain\Model\TwoFactorChallenge;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorChallengeRepository;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TwoFactorChallenge>
 */
final class DoctrineTwoFactorChallengeRepository extends ServiceEntityRepository implements TwoFactorChallengeRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorChallenge::class);
    }

    public function save(TwoFactorChallenge $challenge): void
    {
        $em = $this->getEntityManager();
        $em->persist($challenge);
        $em->flush();
    }

    public function findByTokenHash(TokenHash $hash): ?TwoFactorChallenge
    {
        return $this->findOneBy(['tokenHash' => $hash]);
    }

    /**
     * Precondition: no *unspent* challenge of this user is in the identity map.
     *
     * A DQL UPDATE leaves loaded objects alone, so one already in memory would
     * keep reporting itself as live. The only caller runs at the password step,
     * before any challenge has been loaded. Same reasoning as the password
     * reset repository, where it is written out in full.
     */
    public function consumeOutstandingFor(UserId $userId, DateTimeImmutable $at): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE ' . TwoFactorChallenge::class . ' c
             SET c.consumedAt = :at
             WHERE c.userId = :userId AND c.consumedAt IS NULL AND c.expiresAt > :at',
        )
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->setParameter('userId', $userId, 'identity_user_id')
            ->execute();
    }
}
