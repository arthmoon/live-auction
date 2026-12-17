<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Command\BeginTwoFactorEnrolment;
use App\Identity\Application\Command\BeginTwoFactorEnrolmentHandler;
use App\Identity\Application\Command\CompleteTwoFactorChallenge;
use App\Identity\Application\Command\CompleteTwoFactorChallengeHandler;
use App\Identity\Application\Command\ConfirmTwoFactorEnrolment;
use App\Identity\Application\Command\ConfirmTwoFactorEnrolmentHandler;
use App\Identity\Application\Command\IssueTwoFactorChallenge;
use App\Identity\Application\Command\IssueTwoFactorChallengeHandler;
use App\Identity\Application\Command\RegenerateRecoveryCodes;
use App\Identity\Application\Command\RegenerateRecoveryCodesHandler;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Exception\TwoFactorFailure;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Identity\FakeTotpSecrets;
use App\Tests\Support\Identity\InMemoryTwoFactorChallengeRepository;
use App\Tests\Support\Identity\InMemoryTwoFactorRepository;
use App\Tests\Support\Identity\InMemoryUserRepository;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IssueTwoFactorChallengeHandler::class)]
#[CoversClass(CompleteTwoFactorChallengeHandler::class)]
#[CoversClass(RegenerateRecoveryCodesHandler::class)]
#[CoversClass(IssueTwoFactorChallenge::class)]
#[CoversClass(CompleteTwoFactorChallenge::class)]
#[CoversClass(RegenerateRecoveryCodes::class)]
final class TwoFactorSignInFlowTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private InMemoryUserRepository $users;

    private InMemoryTwoFactorRepository $twoFactors;

    private InMemoryTwoFactorChallengeRepository $challenges;

    private FrozenClock $clock;

    private BeginTwoFactorEnrolmentHandler $begin;

    private ConfirmTwoFactorEnrolmentHandler $confirm;

    private IssueTwoFactorChallengeHandler $issue;

    private CompleteTwoFactorChallengeHandler $complete;

    private RegenerateRecoveryCodesHandler $regenerate;

    /** @var list<RecoveryCode> */
    private array $recoveryCodes = [];

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->twoFactors = new InMemoryTwoFactorRepository();
        $this->challenges = new InMemoryTwoFactorChallengeRepository();
        $this->clock = new FrozenClock(self::NOW);
        $secrets = new FakeTotpSecrets();

        $this->begin = new BeginTwoFactorEnrolmentHandler($this->users, $this->twoFactors, $secrets);
        $this->confirm = new ConfirmTwoFactorEnrolmentHandler($this->twoFactors, $secrets, $this->clock);
        $this->issue = new IssueTwoFactorChallengeHandler($this->twoFactors, $this->challenges, $this->clock);
        $this->complete = new CompleteTwoFactorChallengeHandler($this->users, $this->twoFactors, $this->challenges, $secrets, $this->clock);
        $this->regenerate = new RegenerateRecoveryCodesHandler($this->twoFactors, $secrets, $this->clock);
    }

    /**
     * The common case, and the one that must not be made harder by any of the
     * rest: no second factor means the password was the whole sign-in.
     */
    public function testAnAccountWithoutASecondFactorIsNotChallenged(): void
    {
        $user = $this->user();

        self::assertNull(($this->issue)(new IssueTwoFactorChallenge($user->id()->value)));
        self::assertSame(0, $this->challenges->count());
    }

    /**
     * An enrolment someone started and never finished protects nothing, and
     * must not stand between them and their account.
     */
    public function testAnUnconfirmedEnrolmentDoesNotChallengeAnyone(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        self::assertNull(($this->issue)(new IssueTwoFactorChallenge($user->id()->value)));
    }

    public function testAConfirmedFactorChallengesTheSignIn(): void
    {
        $user = $this->enrolled();

        $challenge = ($this->issue)(new IssueTwoFactorChallenge($user->id()->value));

        self::assertNotNull($challenge);
        self::assertSame(1, $this->challenges->count());
    }

    public function testTheRightCodeFinishesTheSignIn(): void
    {
        $user = $this->enrolled();
        $this->clock->advance('60 seconds');
        $challenge = $this->challengeFor($user);

        $id = ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, $this->currentCode()));

        self::assertTrue($id->equals($user->id()));
    }

    public function testARecoveryCodeFinishesItToo(): void
    {
        $user = $this->enrolled();
        $challenge = $this->challengeFor($user);

        $id = ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, '', $this->recoveryCode(0)->value));

        self::assertTrue($id->equals($user->id()));

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertSame(9, $stored->recoveryCodes()->remaining());
    }

    /**
     * One challenge, one attempt. Otherwise the five tries the account allows
     * become five per challenge, and challenges are free.
     */
    public function testAChallengeIsSpentEvenByAWrongCode(): void
    {
        $user = $this->enrolled();
        $this->clock->advance('60 seconds');
        $challenge = $this->challengeFor($user);

        $this->swallow(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, '000000')));

        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, $this->currentCode())));

        self::assertSame(TwoFactorFailure::State, $failure->failure);
        self::assertStringContainsString('no longer valid', $failure->getMessage());
    }

    public function testAWrongCodeStillCountsTowardsTheLockout(): void
    {
        $user = $this->enrolled();
        $this->clock->advance('60 seconds');

        for ($i = 0; $i < TwoFactor::MAX_FAILURES; ++$i) {
            $challenge = $this->challengeFor($user);
            $this->swallow(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, '000000')));
        }

        // Fresh challenge, right code, and still no.
        $challenge = $this->challengeFor($user);
        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, $this->currentCode())));

        self::assertSame(TwoFactorFailure::Throttled, $failure->failure);
    }

    public function testAWrongRecoveryCodeCountsTheSameWay(): void
    {
        $user = $this->enrolled();
        $challenge = $this->challengeFor($user);

        $this->swallow(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, '', RecoveryCode::generate()->value)));

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertSame(1, $stored->failedAttempts());
    }

    /**
     * A recovery code of the wrong shape cannot match anything, and must not be
     * cheaper than one that could: free attempts are a way to tell the two
     * apart by watching the lockout.
     */
    public function testAMalformedRecoveryCodeCostsAnAttemptToo(): void
    {
        $user = $this->enrolled();
        $challenge = $this->challengeFor($user);

        $this->swallow(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, '', 'nope')));

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertSame(1, $stored->failedAttempts());
    }

    public function testAnUnknownChallengeIsRefused(): void
    {
        $this->enrolled();

        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge(OneTimeToken::generate()->value, '000000')));

        self::assertStringContainsString('no longer valid', $failure->getMessage());
    }

    public function testAnUnparseableChallengeIsRefusedTheSameWay(): void
    {
        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge('', '000000')));

        self::assertStringContainsString('no longer valid', $failure->getMessage());
    }

    public function testAnExpiredChallengeIsRefused(): void
    {
        $user = $this->enrolled();
        $challenge = $this->challengeFor($user);

        $this->clock->advance('6 minutes');

        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, $this->currentCode())));

        self::assertStringContainsString('no longer valid', $failure->getMessage());
    }

    /**
     * Each password step retires the one before it, or every open tab is
     * another live attempt.
     */
    public function testAskingAgainRetiresTheEarlierChallenge(): void
    {
        $user = $this->enrolled();
        $first = $this->challengeFor($user);
        $this->challengeFor($user);

        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($first->value, $this->currentCode())));

        self::assertStringContainsString('no longer valid', $failure->getMessage());
    }

    public function testAnAccountSuspendedBetweenTheTwoStepsDoesNotGetIn(): void
    {
        $user = $this->enrolled();
        $this->clock->advance('60 seconds');
        $challenge = $this->challengeFor($user);

        $user->suspend();
        $this->users->save($user);

        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, $this->currentCode())));

        self::assertStringContainsString('suspended', $failure->getMessage());
    }

    public function testANewListOfRecoveryCodesCostsACode(): void
    {
        $user = $this->enrolled();
        $this->clock->advance('60 seconds');

        $codes = ($this->regenerate)(new RegenerateRecoveryCodes($user->id()->value, $this->currentCode()));

        self::assertCount(10, $codes);

        // The old list is gone entirely, so a code from it no longer works.
        $challenge = $this->challengeFor($user);
        $old = $this->recoveryCode(0)->value;
        $failure = $this->refusalOf(fn(): UserId => ($this->complete)(new CompleteTwoFactorChallenge($challenge->value, '', $old)));

        self::assertSame(TwoFactorFailure::Code, $failure->failure);
    }

    public function testANewListIsRefusedWithoutACode(): void
    {
        $user = $this->enrolled();

        $failure = $this->refusalOf(fn(): array => ($this->regenerate)(new RegenerateRecoveryCodes($user->id()->value, '000000')));

        self::assertSame(TwoFactorFailure::Code, $failure->failure);

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertSame(1, $stored->failedAttempts());
    }

    public function testThereIsNothingToRegenerateWithoutAnEnrolment(): void
    {
        $user = $this->user();

        $failure = $this->refusalOf(fn(): array => ($this->regenerate)(new RegenerateRecoveryCodes($user->id()->value, $this->currentCode())));

        self::assertSame(TwoFactorFailure::State, $failure->failure);
    }

    private function challengeFor(User $user): OneTimeToken
    {
        $challenge = ($this->issue)(new IssueTwoFactorChallenge($user->id()->value));
        self::assertNotNull($challenge);

        return $challenge;
    }

    private function currentCode(): string
    {
        return FakeTotpSecrets::codeFor(TwoFactor::stepAt($this->clock->now()));
    }

    private function recoveryCode(int $index): RecoveryCode
    {
        $code = $this->recoveryCodes[$index] ?? null;
        self::assertInstanceOf(RecoveryCode::class, $code);

        return $code;
    }

    /**
     * @param callable(): mixed $attempt
     */
    private function swallow(callable $attempt): void
    {
        $this->refusalOf($attempt);
    }

    /**
     * @param callable(): mixed $attempt
     */
    private function refusalOf(callable $attempt): TwoFactorFailed
    {
        try {
            $attempt();
        } catch (TwoFactorFailed $failure) {
            return $failure;
        }

        self::fail('This attempt was supposed to be refused.');
    }

    private function user(Role $role = Role::Bidder): User
    {
        $user = User::register(
            UserId::generate(),
            Email::fromString('bidder@example.com'),
            HashedPassword::fromHash('$2y$13$irrelevant'),
            $role,
            new DateTimeImmutable(self::NOW),
        );

        $this->users->save($user);

        return $user;
    }

    private function enrolled(): User
    {
        $user = $this->user();

        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));
        $this->recoveryCodes = ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, $this->currentCode()));

        return $user;
    }
}
