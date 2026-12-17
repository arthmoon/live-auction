<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Role::class)]
final class RoleTest extends TestCase
{
    /**
     * The hierarchy is expressed once, here, instead of in security.yaml —
     * so it can be asserted without booting a kernel.
     */
    public function testEachRoleIncludesTheOnesBelowIt(): void
    {
        self::assertSame(['ROLE_BIDDER'], Role::Bidder->securityRoles());
        self::assertSame(['ROLE_BIDDER', 'ROLE_SELLER'], Role::Seller->securityRoles());
        self::assertSame(['ROLE_BIDDER', 'ROLE_SELLER', 'ROLE_ADMIN'], Role::Admin->securityRoles());
    }

    public function testASellerCanAlsoBid(): void
    {
        self::assertContains('ROLE_BIDDER', Role::Seller->securityRoles());
    }

    /**
     * A seller's account holds other people's money on its way out; an admin's
     * can suspend anyone. A bidder decides for themselves, because a second
     * factor demanded at registration is a second factor nobody enrols in.
     */
    public function testOnlyABidderMaySwitchTheSecondFactorOff(): void
    {
        self::assertFalse(Role::Bidder->requiresSecondFactor());
        self::assertTrue(Role::Seller->requiresSecondFactor());
        self::assertTrue(Role::Admin->requiresSecondFactor());
    }
}
