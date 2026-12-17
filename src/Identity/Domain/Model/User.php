<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\Event\EmailVerified;
use App\Identity\Domain\Event\PasswordChanged;
use App\Identity\Domain\Event\UserRegistered;
use App\Shared\Domain\Aggregate\AggregateRoot;
use DateTimeImmutable;
use DomainException;

/**
 * A person who can sign in.
 *
 * Plain PHP: no Doctrine attribute, no Symfony interface, no container. The
 * mapping lives in XML next to the repository, and the security layer wraps
 * this in its own adapter rather than making it implement UserInterface —
 * otherwise "what a user is to our business" and "what a user is to the
 * firewall" become the same class, and the firewall wins every disagreement.
 */
final class User extends AggregateRoot
{
    private function __construct(
        private readonly UserId $id,
        private readonly Email $email,
        private HashedPassword $passwordHash,
        private readonly Role $role,
        private UserStatus $status,
        private readonly DateTimeImmutable $registeredAt,
    ) {}

    public static function register(
        UserId $id,
        Email $email,
        HashedPassword $passwordHash,
        Role $role,
        DateTimeImmutable $at,
    ): self {
        $user = new self($id, $email, $passwordHash, $role, UserStatus::Pending, $at);

        $user->recordThat(new UserRegistered($id->value, $email->value, $role->value, $at));

        return $user;
    }

    public function id(): UserId
    {
        return $this->id;
    }

    public function email(): Email
    {
        return $this->email;
    }

    public function passwordHash(): HashedPassword
    {
        return $this->passwordHash;
    }

    public function role(): Role
    {
        return $this->role;
    }

    public function status(): UserStatus
    {
        return $this->status;
    }

    public function registeredAt(): DateTimeImmutable
    {
        return $this->registeredAt;
    }

    /**
     * Rehashing happens when the hasher's cost parameters move on. The domain
     * does not decide when that is — it only accepts the new hash.
     *
     * Deliberately silent: the credential did not change, only its encoding.
     * An event here would tell every subscriber that the password was changed
     * every time someone signs in after a cost bump.
     */
    public function replacePasswordHash(HashedPassword $hash): void
    {
        $this->passwordHash = $hash;
    }

    /**
     * The credential itself changes — through a reset link, or later through
     * "change my password" while signed in.
     *
     * Not idempotent, unlike confirmEmail: setting the same password twice is
     * two decisions by the person, and anything watching for credential changes
     * (notify the owner, end other sessions) must see both.
     */
    public function changePassword(HashedPassword $hash, DateTimeImmutable $at): void
    {
        $this->passwordHash = $hash;

        $this->recordThat(new PasswordChanged($this->id->value, $at));
    }

    public function confirmEmail(DateTimeImmutable $at): void
    {
        if (UserStatus::Suspended === $this->status) {
            throw new DomainException('A suspended account cannot be activated by confirming its email.');
        }

        // Idempotent on purpose: a link clicked twice, or followed by a mail
        // client's prefetcher before the person sees it, must not look like a
        // second activation to anything downstream.
        if (UserStatus::Active === $this->status) {
            return;
        }

        $this->status = UserStatus::Active;

        $this->recordThat(new EmailVerified($this->id->value, $this->email->value, $at));
    }

    public function suspend(): void
    {
        $this->status = UserStatus::Suspended;
    }

    public function canBid(): bool
    {
        return $this->status->canBid();
    }
}
