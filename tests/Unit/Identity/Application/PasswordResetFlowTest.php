<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Command\RequestPasswordReset;
use App\Identity\Application\Command\RequestPasswordResetHandler;
use App\Identity\Application\Command\ResetPassword;
use App\Identity\Application\Command\ResetPasswordHandler;
use App\Identity\Domain\Event\PasswordChanged;
use App\Identity\Domain\Exception\PasswordResetFailed;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\PasswordResetId;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Model\UserStatus;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Identity\FakePasswordHasher;
use App\Tests\Support\Identity\InMemoryPasswordResetRepository;
use App\Tests\Support\Identity\InMemoryUserRepository;
use App\Tests\Support\Identity\RecordingPasswordResetMailer;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestPasswordResetHandler::class)]
#[CoversClass(ResetPasswordHandler::class)]
#[CoversClass(RequestPasswordReset::class)]
#[CoversClass(ResetPassword::class)]
final class PasswordResetFlowTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private const string EMAIL = 'bidder@example.com';

    private const string NEW_PASSWORD = 'a far better password';

    private InMemoryUserRepository $users;

    private InMemoryPasswordResetRepository $resets;

    private RecordingPasswordResetMailer $mailer;

    private FrozenClock $clock;

    private RequestPasswordResetHandler $request;

    private ResetPasswordHandler $reset;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->resets = new InMemoryPasswordResetRepository();
        $this->mailer = new RecordingPasswordResetMailer();
        $this->clock = new FrozenClock(self::NOW);

        $this->request = new RequestPasswordResetHandler($this->users, $this->resets, $this->mailer, $this->clock);
        $this->reset = new ResetPasswordHandler($this->users, $this->resets, new FakePasswordHasher(), $this->clock);
    }

    public function testRequestingSendsALinkToTheAddressOnTheAccount(): void
    {
        $this->activeUser();

        ($this->request)(new RequestPasswordReset(self::EMAIL));

        self::assertCount(1, $this->mailer->sent);
        self::assertSame(self::EMAIL, $this->mailer->sent[0]['to']->value);
    }

    public function testWhatIsStoredIsTheHashNotTheLink(): void
    {
        $this->activeUser();

        ($this->request)(new RequestPasswordReset(self::EMAIL));

        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        $stored = $this->resets->all();
        self::assertCount(1, $stored);
        self::assertNotSame($token->value, $stored[0]->tokenHash()->value);
        self::assertSame($token->hash()->value, $stored[0]->tokenHash()->value);
    }

    /**
     * Three different reasons to send nothing, and all three have to look
     * identical from outside: no account, a suspended account, and an address
     * that is not an address. Anything that distinguishes them says whether a
     * given mailbox has an account here.
     */
    public function testAnUnknownAddressIsAnsweredWithSilence(): void
    {
        ($this->request)(new RequestPasswordReset('nobody@example.com'));

        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, $this->resets->count());
    }

    public function testAMalformedAddressIsAnsweredWithTheSameSilence(): void
    {
        ($this->request)(new RequestPasswordReset('not-an-address'));

        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, $this->resets->count());
    }

    public function testASuspendedAccountGetsNoLink(): void
    {
        $user = $this->activeUser();
        $user->suspend();
        $this->users->save($user);

        ($this->request)(new RequestPasswordReset(self::EMAIL));

        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, $this->resets->count());
    }

    /**
     * Someone who registered, never confirmed, and forgot the password has no
     * other way back in.
     */
    public function testAnUnverifiedAccountMayStillResetItsPassword(): void
    {
        $this->pendingUser();

        ($this->request)(new RequestPasswordReset(self::EMAIL));

        self::assertCount(1, $this->mailer->sent);
    }

    /**
     * Setting a password proves nothing about the address, and merging the two
     * proofs would mean a change to one flow quietly changes the other.
     */
    public function testResettingThePasswordDoesNotConfirmTheAddress(): void
    {
        $user = $this->pendingUser();

        $this->completeReset();

        self::assertSame(UserStatus::Pending, $this->users->get($user->id())->status());
    }

    public function testAskingAgainRetiresTheEarlierLink(): void
    {
        $this->activeUser();

        ($this->request)(new RequestPasswordReset(self::EMAIL));
        $first = $this->mailer->lastToken();
        self::assertNotNull($first);

        ($this->request)(new RequestPasswordReset(self::EMAIL));

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('already been used');

        ($this->reset)(new ResetPassword($first->value, self::NEW_PASSWORD));
    }

    public function testTheNewPasswordReplacesTheOldOneAndIsRecorded(): void
    {
        $user = $this->activeUser();
        $before = $user->passwordHash()->value;

        $this->completeReset();

        $after = $this->users->get($user->id());
        self::assertNotSame($before, $after->passwordHash()->value);
        self::assertTrue(
            (new FakePasswordHasher())->verify($after->passwordHash(), self::NEW_PASSWORD),
            'What is stored must be the hash of what the person just chose.',
        );

        $events = $after->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(PasswordChanged::class, $events[0]);
        self::assertSame($user->id()->value, $events[0]->aggregateId());
        self::assertSame(self::NOW, $events[0]->occurredAt()->format(DATE_RFC3339));
        self::assertSame(['userId' => $user->id()->value], $events[0]->payload());
    }

    public function testALinkCannotBeUsedTwice(): void
    {
        $this->activeUser();
        $token = $this->completeReset();

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('already been used');

        ($this->reset)(new ResetPassword($token->value, 'yet another password'));
    }

    public function testAnExpiredLinkIsRefused(): void
    {
        $this->activeUser();
        ($this->request)(new RequestPasswordReset(self::EMAIL));
        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        $this->clock->advance('61 minutes');

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('has expired');

        ($this->reset)(new ResetPassword($token->value, self::NEW_PASSWORD));
    }

    public function testAnUnknownTokenIsRefused(): void
    {
        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('No password reset matches');

        ($this->reset)(new ResetPassword(OneTimeToken::generate()->value, self::NEW_PASSWORD));
    }

    /**
     * An empty token cannot be parsed at all. It still has to come back as the
     * same failure as one that simply does not exist, or the shape of the error
     * becomes a way to probe the token format.
     */
    public function testAnUnparseableTokenIsRefusedTheSameWay(): void
    {
        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('No password reset matches');

        ($this->reset)(new ResetPassword('', self::NEW_PASSWORD));
    }

    /**
     * The one failure in the flow that is allowed to be specific — and the one
     * that must leave the link usable. Burning it over the person's own typo
     * would make them ask for a new one.
     */
    public function testATooShortNewPasswordLeavesTheLinkUsable(): void
    {
        $user = $this->activeUser();
        ($this->request)(new RequestPasswordReset(self::EMAIL));
        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        try {
            ($this->reset)(new ResetPassword($token->value, 'short'));
            self::fail('A password below the minimum length must be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('at least 12 characters', $e->getMessage());
        }

        ($this->reset)(new ResetPassword($token->value, self::NEW_PASSWORD));

        self::assertTrue(
            (new FakePasswordHasher())->verify($this->users->get($user->id())->passwordHash(), self::NEW_PASSWORD),
        );
    }

    /**
     * Suspension can land between the request and the click.
     */
    public function testAnAccountSuspendedAfterTheRequestCannotCompleteTheReset(): void
    {
        $user = $this->activeUser();
        ($this->request)(new RequestPasswordReset(self::EMAIL));
        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        $user->suspend();
        $this->users->save($user);

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('suspended');

        ($this->reset)(new ResetPassword($token->value, self::NEW_PASSWORD));
    }

    /**
     * Two requests that raced each other leave two live links in the same
     * mailbox. Completing either one must kill the other: whoever else can read
     * that mailbox would otherwise still hold a working key, and the person who
     * just reset their password would have no way to know.
     */
    public function testCompletingAResetRetiresEveryOtherLiveLink(): void
    {
        $user = $this->activeUser();
        ($this->request)(new RequestPasswordReset(self::EMAIL));
        $mine = $this->mailer->lastToken();
        self::assertNotNull($mine);

        $other = OneTimeToken::generate();
        $this->resets->save(PasswordReset::issue(
            PasswordResetId::generate(),
            $user->id(),
            $other,
            new DateTimeImmutable(self::NOW),
        ));

        ($this->reset)(new ResetPassword($mine->value, self::NEW_PASSWORD));

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('already been used');

        ($this->reset)(new ResetPassword($other->value, 'a third password here'));
    }

    private function completeReset(): OneTimeToken
    {
        ($this->request)(new RequestPasswordReset(self::EMAIL));

        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        ($this->reset)(new ResetPassword($token->value, self::NEW_PASSWORD));

        return $token;
    }

    private function pendingUser(): User
    {
        $user = User::register(
            UserId::generate(),
            Email::fromString(self::EMAIL),
            HashedPassword::fromHash('$2y$13$the-old-one'),
            Role::Bidder,
            new DateTimeImmutable(self::NOW),
        );

        $this->users->save($user);

        return $user;
    }

    private function activeUser(): User
    {
        $user = $this->pendingUser();
        $user->confirmEmail(new DateTimeImmutable(self::NOW));
        $user->releaseEvents();
        $this->users->save($user);

        return $user;
    }
}
