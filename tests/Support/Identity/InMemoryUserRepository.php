<?php

declare(strict_types=1);

namespace App\Tests\Support\Identity;

use App\Identity\Domain\Exception\UserNotFound;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;

/**
 * Lets the application layer be tested without a database. The port exists
 * precisely so this is possible; if a handler cannot be tested against this,
 * the handler knows something about storage that it should not.
 */
final class InMemoryUserRepository implements UserRepository
{
    /** @var array<string, User> */
    private array $users = [];

    public function save(User $user): void
    {
        $this->users[$user->id()->value] = $user;
    }

    public function get(UserId $id): User
    {
        return $this->users[$id->value] ?? throw UserNotFound::withId($id);
    }

    public function findByEmail(Email $email): ?User
    {
        foreach ($this->users as $user) {
            if ($user->email()->equals($email)) {
                return $user;
            }
        }

        return null;
    }

    public function existsWithEmail(Email $email): bool
    {
        return $this->findByEmail($email) instanceof User;
    }

    public function count(): int
    {
        return \count($this->users);
    }
}
