<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Event\EmailVerified;
use App\Identity\Domain\Event\PasswordChanged;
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
#[CoversClass(EmailVerified::class)]
#[CoversClass(PasswordChanged::class)]
final class UserTest extends TestCase
{
    private const string AT = '2026-12-16T09:00:00+00:00';
    private const string LATER = '2026-12-16T10:00:00+00:00';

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

        $user->confirmEmail(new DateTimeImmutable(self::AT));

        self::assertSame(UserStatus::Active, $user->status());
        self::assertTrue($user->canBid());
    }

    public function testConfirmingTheEmailRecordsAnEventCarryingTheDomainTime(): void
    {
        $user = $this->register();
        $user->releaseEvents();

        $user->confirmEmail(new DateTimeImmutable(self::AT));

        $events = $user->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(EmailVerified::class, $event);
        self::assertSame('identity.email_verified', $event::eventName());
        self::assertSame($user->id()->value, $event->aggregateId());
        self::assertSame(self::AT, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(
            ['userId' => $user->id()->value, 'email' => 'bidder@example.com'],
            $event->payload(),
        );
    }

    /**
     * The link gets followed twice: once by the person, once by whatever
     * prefetched it. Silence on the second pass is not a nicety — everything
     * downstream of EmailVerified would otherwise run a second time.
     */
    public function testConfirmingTheEmailTwiceRecordsOneEvent(): void
    {
        $user = $this->register();
        $user->releaseEvents();

        $user->confirmEmail(new DateTimeImmutable(self::AT));
        $user->confirmEmail(new DateTimeImmutable(self::LATER));

        self::assertSame(UserStatus::Active, $user->status());
        self::assertCount(1, $user->releaseEvents(), 'The second confirmation must record nothing.');
    }

    /**
     * Without this rule, a suspended account could let itself back in by going
     * through the verification link again.
     */
    public function testASuspendedAccountCannotActivateItselfByConfirmingEmail(): void
    {
        $user = $this->register();
        $user->confirmEmail(new DateTimeImmutable(self::AT));
        $user->suspend();

        $this->expectException(DomainException::class);

        $user->confirmEmail(new DateTimeImmutable(self::AT));
    }

    public function testSuspensionStopsBidding(): void
    {
        $user = $this->register();
        $user->confirmEmail(new DateTimeImmutable(self::AT));

        $user->suspend();

        self::assertSame(UserStatus::Suspended, $user->status());
        self::assertFalse($user->canBid());
    }

    public function testThePasswordHashCanBeReplacedWithoutTouchingAnythingElse(): void
    {
        $user = $this->register();
        $before = $user->status();
        $user->releaseEvents();

        $user->replacePasswordHash(HashedPassword::fromHash('$2y$13$newer'));

        self::assertSame('$2y$13$newer', $user->passwordHash()->value);
        self::assertSame($before, $user->status());

        // A rehash is the same credential in a newer encoding. An event here
        // would announce a password change every time someone signs in after a
        // cost bump, and anything listening for a real one would learn to
        // ignore it.
        self::assertSame([], $user->releaseEvents());
    }

    public function testChangingThePasswordIsAnnounced(): void
    {
        $user = $this->register();
        $user->releaseEvents();

        $user->changePassword(HashedPassword::fromHash('$2y$13$chosen'), new DateTimeImmutable(self::LATER));

        self::assertSame('$2y$13$chosen', $user->passwordHash()->value);

        $events = $user->releaseEvents();
        self::assertCount(1, $events);
        $event = $events[0];

        self::assertInstanceOf(PasswordChanged::class, $event);
        self::assertSame('identity.password_changed', $event::eventName());
        self::assertSame($user->id()->value, $event->aggregateId());
        self::assertSame(self::LATER, $event->occurredAt()->format(DATE_RFC3339));
        self::assertSame(['userId' => $user->id()->value], $event->payload());
    }

    /**
     * Not idempotent, unlike confirming an address: choosing the same password
     * twice is two decisions, and anything watching credentials — notify the
     * owner, end other sessions — has to see both.
     */
    public function testChoosingTheSamePasswordAgainIsStillAChange(): void
    {
        $user = $this->register();
        $user->releaseEvents();
        $same = HashedPassword::fromHash('$2y$13$chosen');

        $user->changePassword($same, new DateTimeImmutable(self::AT));
        $user->changePassword($same, new DateTimeImmutable(self::LATER));

        self::assertCount(2, $user->releaseEvents());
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
