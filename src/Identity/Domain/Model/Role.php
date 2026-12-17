<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

/**
 * Sellers are onboarded by hand — the circle is closed by design, so there is
 * no self-service path to Seller and no code that grants it from user input.
 */
enum Role: string
{
    case Bidder = 'bidder';
    case Seller = 'seller';
    case Admin = 'admin';

    /**
     * Sellers and admins may not switch the second factor off.
     *
     * A seller's account holds other people's money on its way out and the
     * power to put a lot in front of an audience; an admin's can suspend anyone.
     * A bidder decides for themselves, because a second factor demanded at
     * registration is a second factor nobody enrols in.
     *
     * The rule lives here rather than in the handler that enforces it, so the
     * next place that needs it — onboarding a seller, say — asks the role
     * instead of carrying its own copy of the comparison.
     */
    public function requiresSecondFactor(): bool
    {
        return self::Bidder !== $this;
    }

    /**
     * @return list<string>
     */
    public function securityRoles(): array
    {
        return match ($this) {
            self::Bidder => ['ROLE_BIDDER'],
            self::Seller => ['ROLE_BIDDER', 'ROLE_SELLER'],
            self::Admin => ['ROLE_BIDDER', 'ROLE_SELLER', 'ROLE_ADMIN'],
        };
    }
}
