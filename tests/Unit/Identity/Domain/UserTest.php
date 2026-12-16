<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Event\UserRegistered;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Model\UserStatus;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(User::class)]
#[CoversClass(UserRegistered::class)]
final class UserTest extends TestCase
{
    private const string AT = '2026-12-16T09:00:00+00:00';

    public function testANewAccountStartsUnprovenAndCannotBid(): void
    {
        $user = $this->register();

        self::assertSame(UserStatus::Pending, $user->status());
        self::assertFalse($user->canBid(), 'An unverified address must not be able to place a bid.');
    }

    public function testRegistrationRecordsAnEventCarryingTheDomainTime(): void
    {
        $user = $this->register();

        $events = $user->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(UserRegistered::class, $event);
        self::assertSame('identity.user_registered', $event::eventName());
        self::assertSame($user->id()->value, $event->aggregateId());
        self::assertSame(self::AT, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            ['userId' => $user->id()->value, 'email' => 'bidder@example.com', 'role' => 'bidder'],
            $event->payload(),
        );
    }

    public function testConfirmingTheEmailActivatesTheAccount(): void
    {
        $user = $this->register();

        $user->confirmEmail();

        self::assertSame(UserStatus::Active, $user->status());
        self::assertTrue($user->canBid());
    }

    /**
     * Without this rule, a suspended account could let itself back in by going
     * through the verification link again.
     */
    public function testASuspendedAccountCannotActivateItselfByConfirmingEmail(): void
    {
        $user = $this->register();
        $user->confirmEmail();
        $user->suspend();

        $this->expectException(DomainException::class);

        $user->confirmEmail();
    }

    public function testSuspensionStopsBidding(): void
    {
        $user = $this->register();
        $user->confirmEmail();

        $user->suspend();

        self::assertSame(UserStatus::Suspended, $user->status());
        self::assertFalse($user->canBid());
    }

    public function testThePasswordHashCanBeReplacedWithoutTouchingAnythingElse(): void
    {
        $user = $this->register();
        $before = $user->status();

        $user->replacePasswordHash(HashedPassword::fromHash('$2y$13$newer'));

        self::assertSame('$2y$13$newer', $user->passwordHash()->value);
        self::assertSame($before, $user->status());
    }

    private function register(): User
    {
        return User::register(
            UserId::generate(),
            Email::fromString('bidder@example.com'),
            HashedPassword::fromHash('$2y$13$original'),
            Role::Bidder,
            new DateTimeImmutable(self::AT),
        );
    }
}
