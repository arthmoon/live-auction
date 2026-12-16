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
