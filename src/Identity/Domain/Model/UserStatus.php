<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

enum UserStatus: string
{
    /** Registered, but the address has not been proved yet. May browse, may not bid. */
    case Pending = 'pending';

    case Active = 'active';

    /** Shut out by an administrator: shill bidding, chargebacks, abuse. */
    case Suspended = 'suspended';

    public function canBid(): bool
    {
        return self::Active === $this;
    }

    public function canAuthenticate(): bool
    {
        return self::Suspended !== $this;
    }
}
