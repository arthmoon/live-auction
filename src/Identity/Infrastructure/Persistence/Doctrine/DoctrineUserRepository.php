<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine;

use App\Identity\Domain\Exception\EmailAlreadyRegistered;
use App\Identity\Domain\Exception\UserNotFound;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<User>
 */
final class DoctrineUserRepository extends ServiceEntityRepository implements UserRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function save(User $user): void
    {
        $em = $this->getEntityManager();
        $em->persist($user);

        try {
            $em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // The index is the real guarantee. The handler's prior check only
            // narrows the window; two concurrent registrations both pass it and
            // one of them arrives here. Translate it back into the domain's own
            // vocabulary so callers never have to know a database was involved.
            throw EmailAlreadyRegistered::for($user->email(), $e);
        }
    }

    public function get(UserId $id): User
    {
        return $this->find($id) ?? throw UserNotFound::withId($id);
    }

    public function findByEmail(Email $email): ?User
    {
        return $this->findOneBy(['email' => $email]);
    }

    public function existsWithEmail(Email $email): bool
    {
        $count = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.email = :email')
            ->setParameter('email', $email, 'identity_email')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }
}
