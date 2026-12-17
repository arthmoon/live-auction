<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Exception\EmailAlreadyRegistered;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\PlainPassword;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;
use Psr\Clock\ClockInterface;

final readonly class RegisterUserHandler
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher,
        private ClockInterface $clock,
    ) {}

    public function __invoke(RegisterUser $command): UserId
    {
        $email = Email::fromString($command->email);
        $password = PlainPassword::fromString($command->plainPassword);

        // A courtesy check, not the guarantee. Two requests can both pass it;
        // the unique index on the email column is what actually decides, and
        // the repository translates that violation back into this exception.
        if ($this->users->existsWithEmail($email)) {
            throw EmailAlreadyRegistered::for($email);
        }

        $user = User::register(
            UserId::generate(),
            $email,
            $this->hasher->hash($password),
            Role::Bidder,
            $this->clock->now(),
        );

        $this->users->save($user);

        return $user->id();
    }
}
