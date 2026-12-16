<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use InvalidArgumentException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * The seam between the firewall and the domain. Security asks for a user by
 * whatever string it has; this loads the aggregate through the port and hands
 * back the adapter.
 *
 * @implements UserProviderInterface<SecurityUser>
 */
final readonly class DomainUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(private UserRepository $users) {}

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        try {
            $email = Email::fromString($identifier);
        } catch (InvalidArgumentException) {
            // A malformed identifier is not an error worth distinguishing from
            // an unknown one: saying "that is not an email" tells an attacker
            // which guesses are worth refining.
            throw new UserNotFoundException();
        }

        $user = $this->users->findByEmail($email)
            ?? throw new UserNotFoundException();

        // Suspension is enforced at the gate, not at the point of use: an
        // account that can still obtain a token can still act for the token's
        // lifetime. The rule itself belongs to the domain — asking the status
        // whether it may authenticate keeps it in one place, where it can be
        // changed without hunting through infrastructure for comparisons.
        if (!$user->status()->canAuthenticate()) {
            throw new UserNotFoundException();
        }

        return SecurityUser::fromDomain($user);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof SecurityUser) {
            throw new UnsupportedUserException(\sprintf('Expected %s, got %s.', SecurityUser::class, $user::class));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return SecurityUser::class === $class || is_subclass_of($class, SecurityUser::class);
    }

    /**
     * Called when the hasher's parameters have moved on and the plaintext
     * happens to be available — which is only ever at sign-in.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof SecurityUser) {
            return;
        }

        $domainUser = $this->users->findByEmail(Email::fromString($user->email));

        if (!$domainUser instanceof User) {
            return;
        }

        $domainUser->replacePasswordHash(HashedPassword::fromHash($newHashedPassword));
        $this->users->save($domainUser);
    }
}
