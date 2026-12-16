<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\UserStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Two questions, deliberately separate. "May this account sign in" and "may it
 * place a bid" have different answers for a pending account, and collapsing
 * them into one flag is how an unverified address ends up bidding.
 */
#[CoversClass(UserStatus::class)]
final class UserStatusTest extends TestCase
{
    public function testOnlyAnActiveAccountMayBid(): void
    {
        self::assertFalse(UserStatus::Pending->canBid(), 'An unproven address must not bid.');
        self::assertTrue(UserStatus::Active->canBid());
        self::assertFalse(UserStatus::Suspended->canBid());
    }

    public function testASuspendedAccountIsTheOnlyOneRefusedAtTheGate(): void
    {
        self::assertTrue(
            UserStatus::Pending->canAuthenticate(),
            'A pending account must still be able to sign in — otherwise it can never reach the page that lets it verify.',
        );
        self::assertTrue(UserStatus::Active->canAuthenticate());
        self::assertFalse(UserStatus::Suspended->canAuthenticate());
    }

    public function testEveryStatusAnswersBothQuestions(): void
    {
        foreach (UserStatus::cases() as $status) {
            self::assertIsBool($status->canBid());
            self::assertIsBool($status->canAuthenticate());
        }
    }
}
