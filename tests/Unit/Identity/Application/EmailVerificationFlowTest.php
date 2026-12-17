<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Command\RequestEmailVerification;
use App\Identity\Application\Command\RequestEmailVerificationHandler;
use App\Identity\Application\Command\VerifyEmail;
use App\Identity\Application\Command\VerifyEmailHandler;
use App\Identity\Domain\Event\EmailVerified;
use App\Identity\Domain\Exception\VerificationFailed;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Model\UserStatus;
use App\Identity\Domain\Model\VerificationToken;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Identity\InMemoryEmailVerificationRepository;
use App\Tests\Support\Identity\InMemoryUserRepository;
use App\Tests\Support\Identity\RecordingVerificationMailer;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestEmailVerificationHandler::class)]
#[CoversClass(VerifyEmailHandler::class)]
#[CoversClass(RequestEmailVerification::class)]
#[CoversClass(VerifyEmail::class)]
final class EmailVerificationFlowTest extends TestCase
{
    private const string NOW = '2026-12-16T09:00:00+00:00';

    private InMemoryUserRepository $users;

    private InMemoryEmailVerificationRepository $verifications;

    private RecordingVerificationMailer $mailer;

    private FrozenClock $clock;

    private RequestEmailVerificationHandler $request;

    private VerifyEmailHandler $verify;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->verifications = new InMemoryEmailVerificationRepository();
        $this->mailer = new RecordingVerificationMailer();
        $this->clock = new FrozenClock(self::NOW);

        $this->request = new RequestEmailVerificationHandler($this->users, $this->verifications, $this->mailer, $this->clock);
        $this->verify = new VerifyEmailHandler($this->users, $this->verifications, $this->clock);
    }

    public function testRequestingSendsALinkToTheAddressOnTheAccount(): void
    {
        $user = $this->pendingUser();

        ($this->request)(new RequestEmailVerification($user->id()->value));

        self::assertCount(1, $this->mailer->sent);
        self::assertSame('bidder@example.com', $this->mailer->sent[0]['to']->value);
    }

    public function testWhatIsStoredIsTheHashNotTheLink(): void
    {
        $user = $this->pendingUser();

        ($this->request)(new RequestEmailVerification($user->id()->value));

        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        $stored = $this->verifications->all();
        self::assertCount(1, $stored);

        self::assertStringNotContainsString($token->value, $stored[0]->tokenHash()->value);
        self::assertTrue($stored[0]->tokenHash()->equals($token->hash()));
    }

    /**
     * An old message — forwarded, left in a shared inbox, sitting in a backup —
     * must stop working the moment a new one is sent.
     */
    public function testAskingAgainRetiresTheEarlierLink(): void
    {
        $user = $this->pendingUser();

        ($this->request)(new RequestEmailVerification($user->id()->value));
        $first = $this->mailer->lastToken();
        self::assertNotNull($first);

        ($this->request)(new RequestEmailVerification($user->id()->value));

        $this->expectException(VerificationFailed::class);

        ($this->verify)(new VerifyEmail($first->value));
    }

    public function testTheNewestLinkStillWorksAfterReissuing(): void
    {
        $user = $this->pendingUser();

        ($this->request)(new RequestEmailVerification($user->id()->value));
        ($this->request)(new RequestEmailVerification($user->id()->value));

        $latest = $this->mailer->lastToken();
        self::assertNotNull($latest);

        ($this->verify)(new VerifyEmail($latest->value));

        self::assertSame(UserStatus::Active, $this->users->get($user->id())->status());
    }

    public function testVerifyingActivatesTheAccountAndRecordsIt(): void
    {
        $user = $this->pendingUser();
        ($this->request)(new RequestEmailVerification($user->id()->value));
        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        $user->releaseEvents();

        $id = ($this->verify)(new VerifyEmail($token->value));

        $verified = $this->users->get($id);
        self::assertSame(UserStatus::Active, $verified->status());
        self::assertTrue($verified->canBid(), 'Verification is what makes an account able to bid.');

        $events = $verified->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(EmailVerified::class, $events[0]);
        self::assertSame(self::NOW, $events[0]->occurredAt()->format(DATE_RFC3339));
    }

    public function testALinkCannotBeUsedTwice(): void
    {
        $user = $this->pendingUser();
        ($this->request)(new RequestEmailVerification($user->id()->value));
        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        ($this->verify)(new VerifyEmail($token->value));

        $this->expectException(VerificationFailed::class);

        ($this->verify)(new VerifyEmail($token->value));
    }

    public function testAnExpiredLinkIsRefused(): void
    {
        $user = $this->pendingUser();
        ($this->request)(new RequestEmailVerification($user->id()->value));
        $token = $this->mailer->lastToken();
        self::assertNotNull($token);

        $this->clock->advance('25 hours');

        $this->expectException(VerificationFailed::class);

        ($this->verify)(new VerifyEmail($token->value));
    }

    public function testAnUnknownTokenIsRefusedTheSameWay(): void
    {
        $this->expectException(VerificationFailed::class);

        ($this->verify)(new VerifyEmail(VerificationToken::generate()->value));
    }

    /**
     * Nothing to prove, and sending anyway would let a shut-out account be used
     * to deliver mail to an address of someone else's choosing.
     */
    public function testNoLinkIsSentToAnAccountThatIsNotPending(): void
    {
        $user = $this->pendingUser();
        $user->confirmEmail(new DateTimeImmutable(self::NOW));
        $this->users->save($user);

        ($this->request)(new RequestEmailVerification($user->id()->value));

        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, $this->verifications->count());
    }

    public function testNoLinkIsSentToASuspendedAccount(): void
    {
        $user = $this->pendingUser();
        $user->suspend();
        $this->users->save($user);

        ($this->request)(new RequestEmailVerification($user->id()->value));

        self::assertSame([], $this->mailer->sent);
    }

    private function pendingUser(): User
    {
        $user = User::register(
            UserId::generate(),
            Email::fromString('bidder@example.com'),
            HashedPassword::fromHash('$2y$13$irrelevant'),
            Role::Bidder,
            new DateTimeImmutable(self::NOW),
        );

        $this->users->save($user);

        return $user;
    }
}
