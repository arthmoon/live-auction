<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Exception\TwoFactorFailure;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\TwoFactorChallenge;
use App\Identity\Domain\Model\TwoFactorChallengeId;
use App\Identity\Domain\Model\UserId;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TwoFactorChallenge::class)]
final class TwoFactorChallengeTest extends TestCase
{
    private const string ISSUED = '2026-12-17T09:00:00+00:00';

    public function testTheChallengeItselfIsNotKept(): void
    {
        $token = OneTimeToken::generate();

        $challenge = $this->issue($token);

        self::assertSame($token->hash()->value, $challenge->tokenHash()->value);
        self::assertNotSame($token->value, $challenge->tokenHash()->value);
    }

    /**
     * Five minutes: long enough to unlock a phone and read six digits, short
     * enough that a challenge left in a proxy log is worthless by the time
     * anyone reads it.
     */
    public function testItLivesForFiveMinutes(): void
    {
        $challenge = $this->issue();

        self::assertSame(self::ISSUED, $challenge->issuedAt()->format(DATE_RFC3339));
        self::assertSame('2026-12-17T09:05:00+00:00', $challenge->expiresAt()->format(DATE_RFC3339));
    }

    public function testANewChallengeIsUnspent(): void
    {
        $challenge = $this->issue();

        self::assertFalse($challenge->isConsumed());
        self::assertNull($challenge->consumedAt());
    }

    public function testConsumingRecordsWhen(): void
    {
        $challenge = $this->issue();

        $challenge->consume(new DateTimeImmutable('2026-12-17T09:01:00+00:00'));

        self::assertTrue($challenge->isConsumed());
        self::assertSame('2026-12-17T09:01:00+00:00', $challenge->consumedAt()?->format(DATE_RFC3339));
    }

    /**
     * One challenge, one attempt. A challenge that survived a wrong code would
     * turn the five tries the account allows into five per challenge and as
     * many challenges as anyone cares to ask for.
     */
    public function testItCannotBeSpentTwice(): void
    {
        $challenge = $this->issue();
        $challenge->consume(new DateTimeImmutable(self::ISSUED));

        $this->expectException(TwoFactorFailed::class);
        $this->expectExceptionMessage('no longer valid');

        $challenge->consume(new DateTimeImmutable(self::ISSUED));
    }

    public function testAnExpiredChallengeIsRefused(): void
    {
        $challenge = $this->issue();

        $this->expectException(TwoFactorFailed::class);

        $challenge->consume(new DateTimeImmutable('2026-12-17T09:05:01+00:00'));
    }

    public function testTheExpiryInstantItselfIsTooLate(): void
    {
        $challenge = $this->issue();

        self::assertTrue($challenge->hasExpiredAt(new DateTimeImmutable('2026-12-17T09:05:00+00:00')));
        self::assertFalse($challenge->hasExpiredAt(new DateTimeImmutable('2026-12-17T09:04:59+00:00')));
    }

    /**
     * Spent and expired answer identically, and so does a challenge that never
     * existed — the caller must not be able to probe which ones are real.
     */
    public function testSpentAndExpiredAreIndistinguishable(): void
    {
        $spent = $this->issue();
        $spent->consume(new DateTimeImmutable(self::ISSUED));

        $expired = $this->issue();

        $first = $this->refusalOf($spent, new DateTimeImmutable(self::ISSUED));
        $second = $this->refusalOf($expired, new DateTimeImmutable('2026-12-17T10:00:00+00:00'));

        self::assertSame($first->getMessage(), $second->getMessage());
        self::assertSame(TwoFactorFailure::State, $first->failure);
        self::assertSame(TwoFactorFailure::State, $second->failure);
    }

    public function testItRemembersWhoItIsFor(): void
    {
        $userId = UserId::generate();

        $challenge = TwoFactorChallenge::issue(
            TwoFactorChallengeId::generate(),
            $userId,
            OneTimeToken::generate(),
            new DateTimeImmutable(self::ISSUED),
        );

        self::assertTrue($challenge->userId()->equals($userId));
    }

    public function testEachChallengeHasItsOwnIdentity(): void
    {
        self::assertNotSame($this->issue()->id()->value, $this->issue()->id()->value);
    }

    private function refusalOf(TwoFactorChallenge $challenge, DateTimeImmutable $at): TwoFactorFailed
    {
        try {
            $challenge->consume($at);
        } catch (TwoFactorFailed $failure) {
            return $failure;
        }

        self::fail('This challenge was supposed to be refused.');
    }

    private function issue(?OneTimeToken $token = null): TwoFactorChallenge
    {
        return TwoFactorChallenge::issue(
            TwoFactorChallengeId::generate(),
            UserId::generate(),
            $token ?? OneTimeToken::generate(),
            new DateTimeImmutable(self::ISSUED),
        );
    }
}
