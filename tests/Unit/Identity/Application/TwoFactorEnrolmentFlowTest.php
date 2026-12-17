<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Command\BeginTwoFactorEnrolment;
use App\Identity\Application\Command\BeginTwoFactorEnrolmentHandler;
use App\Identity\Application\Command\ConfirmTwoFactorEnrolment;
use App\Identity\Application\Command\ConfirmTwoFactorEnrolmentHandler;
use App\Identity\Application\Command\DisableTwoFactor;
use App\Identity\Application\Command\DisableTwoFactorHandler;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Identity\FakeTotpSecrets;
use App\Tests\Support\Identity\InMemoryTwoFactorRepository;
use App\Tests\Support\Identity\InMemoryUserRepository;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BeginTwoFactorEnrolmentHandler::class)]
#[CoversClass(ConfirmTwoFactorEnrolmentHandler::class)]
#[CoversClass(DisableTwoFactorHandler::class)]
#[CoversClass(BeginTwoFactorEnrolment::class)]
#[CoversClass(ConfirmTwoFactorEnrolment::class)]
#[CoversClass(DisableTwoFactor::class)]
final class TwoFactorEnrolmentFlowTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private InMemoryUserRepository $users;

    private InMemoryTwoFactorRepository $twoFactors;

    private FrozenClock $clock;

    private BeginTwoFactorEnrolmentHandler $begin;

    private ConfirmTwoFactorEnrolmentHandler $confirm;

    private DisableTwoFactorHandler $disable;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->twoFactors = new InMemoryTwoFactorRepository();
        $this->clock = new FrozenClock(self::NOW);
        $secrets = new FakeTotpSecrets();

        $this->begin = new BeginTwoFactorEnrolmentHandler($this->users, $this->twoFactors, $secrets);
        $this->confirm = new ConfirmTwoFactorEnrolmentHandler($this->twoFactors, $secrets, $this->clock);
        $this->disable = new DisableTwoFactorHandler($this->users, $this->twoFactors, $secrets, $this->clock);
    }

    public function testBeginningEnrolmentStoresAnUnconfirmedSecret(): void
    {
        $user = $this->user();

        $secret = ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        self::assertStringContainsString('otpauth://totp/', $secret->provisioningUri);

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertFalse($stored->isConfirmed(), 'A scanned QR code is not evidence that the phone agrees with us.');
    }

    public function testConfirmingTurnsItOnAndReturnsTenCodes(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        $codes = ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, $this->currentCode()));

        self::assertCount(10, $codes);
        self::assertContainsOnlyInstancesOf(RecoveryCode::class, $codes);

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertTrue($stored->isConfirmed());
        self::assertSame(10, $stored->recoveryCodes()->remaining());
    }

    public function testTheCodesAreTheOnesStored(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        $codes = ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, $this->currentCode()));

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);

        // What is kept is the hash. Nothing that was handed to the person can
        // be read back out of the row.
        foreach ($codes as $code) {
            self::assertTrue($stored->recoveryCodes()->hasUnused($code->hash()));
            self::assertArrayNotHasKey($code->value, $stored->recoveryCodes()->toArray());
        }
    }

    public function testAWrongCodeConfirmsNothing(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        try {
            ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, '000000'));
            self::fail('A code that matches no step must not confirm an enrolment.');
        } catch (TwoFactorFailed $e) {
            self::assertStringContainsString('does not match', $e->getMessage());
        }

        $stored = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($stored);
        self::assertFalse($stored->isConfirmed());
    }

    public function testAnEmptyCodeIsNotEvenLookedUp(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        $this->expectException(TwoFactorFailed::class);

        ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, ''));
    }

    public function testConfirmingWithoutEnrollingFirstIsRefused(): void
    {
        $user = $this->user();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('no second factor');

        ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, $this->currentCode()));
    }

    /**
     * An abandoned scan proves nothing, so starting again replaces it rather
     * than leaving a secret lying around that nobody is going to use.
     */
    public function testStartingAgainReplacesAnAbandonedEnrolment(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));
        $first = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($first);

        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        $second = $this->twoFactors->findForUser($user->id());
        self::assertNotNull($second);
        self::assertNotSame($first->id()->value, $second->id()->value);
        self::assertSame(1, $this->twoFactors->count(), 'At most one second factor per account.');
    }

    /**
     * Otherwise anyone holding a live session could swap the second factor for
     * one of their own and keep the account for good.
     */
    public function testAConfirmedFactorCannotBeQuietlyReplaced(): void
    {
        $user = $this->enrolled();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already confirmed');

        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));
    }

    public function testDisablingNeedsACodeAndThenRemovesIt(): void
    {
        $user = $this->enrolled();

        $this->clock->advance('60 seconds');

        ($this->disable)(new DisableTwoFactor($user->id()->value, $this->currentCode()));

        self::assertNull($this->twoFactors->findForUser($user->id()));
    }

    public function testDisablingWithTheWrongCodeLeavesItInPlace(): void
    {
        $user = $this->enrolled();

        try {
            ($this->disable)(new DisableTwoFactor($user->id()->value, '000000'));
            self::fail('Switching the second factor off is exactly what a stolen session wants to do.');
        } catch (TwoFactorFailed $e) {
            self::assertStringContainsString('does not match', $e->getMessage());
        }

        self::assertNotNull($this->twoFactors->findForUser($user->id()));
    }

    /**
     * The code that confirmed the enrolment is spent, so the same one cannot
     * immediately switch it off again.
     */
    public function testTheCodeThatSwitchedItOnCannotSwitchItOff(): void
    {
        $user = $this->enrolled();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('already been accepted');

        ($this->disable)(new DisableTwoFactor($user->id()->value, $this->currentCode()));
    }

    public function testASellerMayNotSwitchItOff(): void
    {
        $user = $this->enrolled(Role::Seller);

        $this->clock->advance('60 seconds');

        try {
            ($this->disable)(new DisableTwoFactor($user->id()->value, $this->currentCode()));
            self::fail('A seller holds other people\'s money on its way out.');
        } catch (TwoFactorFailed $e) {
            // Told plainly, and told before the code is even looked at: this is
            // policy, not a failed check, and "wrong code" would send them
            // looking for a problem with their phone.
            self::assertStringContainsString('may not switch its second factor off', $e->getMessage());
        }

        self::assertNotNull($this->twoFactors->findForUser($user->id()));
    }

    public function testAnUnconfirmedEnrolmentIsDroppedWithoutACode(): void
    {
        $user = $this->user();
        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));

        ($this->disable)(new DisableTwoFactor($user->id()->value, ''));

        self::assertNull($this->twoFactors->findForUser($user->id()));
    }

    public function testDisablingWhenNothingIsEnrolledIsRefused(): void
    {
        $user = $this->user();

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('no second factor');

        ($this->disable)(new DisableTwoFactor($user->id()->value, $this->currentCode()));
    }

    private function currentCode(): string
    {
        return FakeTotpSecrets::codeFor(
            intdiv($this->clock->now()->getTimestamp(), TwoFactor::STEP_SECONDS),
        );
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

    private function enrolled(Role $role = Role::Bidder): User
    {
        $user = $this->user($role);

        ($this->begin)(new BeginTwoFactorEnrolment($user->id()->value));
        ($this->confirm)(new ConfirmTwoFactorEnrolment($user->id()->value, $this->currentCode()));

        return $user;
    }
}
