<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Domain\Model\User;
use App\Shared\Contract\Identity\AuthenticatedUser;
use Deprecated;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * What a user looks like to the firewall.
 *
 * The domain User does not implement UserInterface, and this class is the
 * reason it does not have to. Merge the two and the security component's
 * requirements start dictating the shape of the aggregate: a getRoles() that
 * must return strings in a particular format, a getUserIdentifier() that fixes
 * which field is the login, serialization rules for the session. Every one of
 * those is a framework concern wearing a domain method's name.
 *
 * Carries the domain identifier as well as the login, so a request that has
 * been authenticated can address the aggregate without a second lookup by
 * email.
 */
final readonly class SecurityUser implements AuthenticatedUser, PasswordAuthenticatedUserInterface, UserInterface
{
    private const string BIDDER = 'ROLE_BIDDER';

    /**
     * @param non-empty-string $email
     * @param list<string>     $roles
     */
    public function __construct(
        public string $userId,
        public string $email,
        private string $passwordHash,
        private array $roles,
        public bool $canBid,
    ) {}

    /**
     * The one thing other contexts may ask. Deliberately not getUserIdentifier():
     * that is the email, because the firewall and the JWT agree on it, and an
     * address can change while an id cannot.
     */
    public function id(): string
    {
        return $this->userId;
    }

    /**
     * An account whose address is not proved yet may sign in and look
     * around; it may not bid. That is held back as a role rather than
     * checked at the endpoint, so "may this request bid" is one
     * #[IsGranted('ROLE_BIDDER')] and nobody has to remember a second check.
     *
     * The flag was carried here from the start and read by nothing until
     * bidding existed — a rule with no one enforcing it.
     */
    public static function fromDomain(User $user): self
    {
        $roles = $user->role()->securityRoles();

        if (!$user->canBid()) {
            $roles = array_values(array_diff($roles, [self::BIDDER]));
        }

        return new self(
            $user->id()->value,
            $user->email()->value,
            $user->passwordHash()->value,
            $roles,
            $user->canBid(),
        );
    }

    /**
     * The email, not the id: json_login submits it and the JWT carries it, so
     * the identifier has to be the thing both ends already agree on. The
     * consequence is that changing an address invalidates tokens issued to the
     * old one — which is the behaviour we want anyway.
     */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    /**
     * Still declared by UserInterface in 7.4, empty here on purpose, and marked
     * so Symfony stops asking. Nothing needs wiping at this point: the hash is
     * absent from __serialize below, which is where the erasing now happens.
     */
    #[Deprecated(message: 'Credentials are dropped in __serialize() instead.', since: '7.3')]
    public function eraseCredentials(): void {}

    /**
     * The hash is absent by construction rather than by removal: anything added
     * to this class is left out of the serialised form until someone adds it
     * here on purpose.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'userId' => $this->userId,
            'email' => $this->email,
            'roles' => $this->roles,
            'canBid' => $this->canBid,
        ];
    }
}
