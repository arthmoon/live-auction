<?php

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Exception\UserNotFound;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;

/**
 * Declared by the domain, implemented by infrastructure. The direction of this
 * dependency is the whole architecture in one file.
 */
interface UserRepository
{
    public function save(User $user): void;

    /**
     * @throws UserNotFound
     */
    public function get(UserId $id): User;

    public function findByEmail(Email $email): ?User;

    /**
     * Separate from findByEmail because asking "does this exist" should not
     * load an aggregate, and because the answer is a race: the unique index is
     * what actually enforces it. See User::register.
     */
    public function existsWithEmail(Email $email): bool;
}
