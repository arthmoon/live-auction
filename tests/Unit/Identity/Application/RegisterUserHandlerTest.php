<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Command\RegisterUser;
use App\Identity\Application\Command\RegisterUserHandler;
use App\Identity\Domain\Exception\EmailAlreadyRegistered;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\UserStatus;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Identity\FakePasswordHasher;
use App\Tests\Support\Identity\InMemoryUserRepository;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RegisterUserHandler::class)]
#[CoversClass(RegisterUser::class)]
final class RegisterUserHandlerTest extends TestCase
{
    private InMemoryUserRepository $users;

    private RegisterUserHandler $handler;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->handler = new RegisterUserHandler(
            $this->users,
            new FakePasswordHasher(),
            new FrozenClock('2026-12-16T09:00:00+00:00'),
        );
    }

    public function testItStoresAPendingBidderStampedWithTheInjectedTime(): void
    {
        $id = ($this->handler)(new RegisterUser('Bidder@Example.com', 'correct horse battery staple'));

        $user = $this->users->get($id);

        self::assertSame('bidder@example.com', $user->email()->value, 'The address is normalised on the way in.');
        self::assertSame(Role::Bidder, $user->role());
        self::assertSame(UserStatus::Pending, $user->status());
        self::assertSame('2026-12-16T09:00:00+00:00', $user->registeredAt()->format(DATE_RFC3339));
    }

    public function testThePlaintextPasswordIsNeverStored(): void
    {
        $plain = 'correct horse battery staple';

        $id = ($this->handler)(new RegisterUser('bidder@example.com', $plain));

        $stored = $this->users->get($id)->passwordHash();

        self::assertStringNotContainsString($plain, $stored->value);
        self::assertTrue(
            (new FakePasswordHasher())->verify($stored, $plain),
            'What was stored must be what the hasher produced — not the input, and not something else.',
        );
    }

    public function testRegisteringTwiceWithTheSameAddressIsRejected(): void
    {
        ($this->handler)(new RegisterUser('bidder@example.com', 'the first password'));

        $this->expectException(EmailAlreadyRegistered::class);

        try {
            ($this->handler)(new RegisterUser('bidder@example.com', 'the second password'));
        } finally {
            self::assertSame(1, $this->users->count());
        }
    }

    /**
     * Case folding happens before the uniqueness check, not after. Otherwise
     * two spellings of one mailbox each get an account and the unique index
     * fails later, in a transaction nobody expected to fail.
     */
    public function testUniquenessIsCheckedAgainstTheNormalisedAddress(): void
    {
        ($this->handler)(new RegisterUser('bidder@example.com', 'the first password'));

        $this->expectException(EmailAlreadyRegistered::class);

        ($this->handler)(new RegisterUser('BIDDER@EXAMPLE.COM', 'the second password'));
    }

    public function testAMalformedAddressNeverReachesStorage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            ($this->handler)(new RegisterUser('not-an-address', 'a valid enough password'));
        } finally {
            self::assertSame(0, $this->users->count());
        }
    }

    public function testTheAggregateCarriesItsEventForTheOutboxToCollect(): void
    {
        $id = ($this->handler)(new RegisterUser('bidder@example.com', 'a valid enough password'));

        self::assertTrue(
            $this->users->get($id)->hasRecordedEvents(),
            'Events must still be on the aggregate: publishing them is the transaction boundary\'s job, not the handler\'s.',
        );
    }

    public function testRegistrationCannotProduceAnythingButABidder(): void
    {
        $command = new RegisterUser('seller@example.com', 'a valid enough password');

        self::assertSame(
            ['email', 'plainPassword'],
            array_keys(get_object_vars($command)),
            'If a role ever becomes an input here, self-service seller accounts become possible.',
        );
    }
}
