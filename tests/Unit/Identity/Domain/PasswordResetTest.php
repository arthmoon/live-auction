<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Exception\PasswordResetFailed;
use App\Identity\Domain\Model\OneTimeToken;
use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\PasswordResetId;
use App\Identity\Domain\Model\UserId;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PasswordReset::class)]
#[CoversClass(PasswordResetFailed::class)]
final class PasswordResetTest extends TestCase
{
    private const string ISSUED = '2026-12-17T09:00:00+00:00';

    public function testTheTokenItselfIsNotKept(): void
    {
        $token = OneTimeToken::generate();

        $reset = $this->issue($token);

        self::assertSame($token->hash()->value, $reset->tokenHash()->value);
        self::assertNotSame($token->value, $reset->tokenHash()->value);
    }

    /**
     * One hour, not the twenty-four an email verification gets. A reset link
     * hands over the account; a verification link only proves someone can read
     * a mailbox.
     */
    public function testTheLinkIsGoodForOneHour(): void
    {
        $reset = $this->issue();

        self::assertSame(self::ISSUED, $reset->issuedAt()->format(DATE_RFC3339));
        self::assertSame('2026-12-17T10:00:00+00:00', $reset->expiresAt()->format(DATE_RFC3339));
    }

    public function testANewResetIsUnspent(): void
    {
        $reset = $this->issue();

        self::assertFalse($reset->isConsumed());
        self::assertNull($reset->consumedAt());
    }

    public function testConsumingRecordsWhen(): void
    {
        $reset = $this->issue();

        $reset->consume(new DateTimeImmutable('2026-12-17T09:30:00+00:00'));

        self::assertTrue($reset->isConsumed());
        self::assertSame('2026-12-17T09:30:00+00:00', $reset->consumedAt()?->format(DATE_RFC3339));
    }

    public function testTheSameLinkCannotBeSpentTwice(): void
    {
        $reset = $this->issue();
        $reset->consume(new DateTimeImmutable(self::ISSUED));

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('already been used');

        $reset->consume(new DateTimeImmutable(self::ISSUED));
    }

    public function testAnExpiredLinkIsRefused(): void
    {
        $reset = $this->issue();

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('has expired');

        $reset->consume(new DateTimeImmutable('2026-12-17T10:00:01+00:00'));
    }

    /**
     * The boundary belongs to expiry. Giving the link one extra instant is
     * harmless until it is the instant someone argues about.
     */
    public function testTheExpiryInstantItselfIsTooLate(): void
    {
        $reset = $this->issue();

        self::assertTrue($reset->hasExpiredAt(new DateTimeImmutable('2026-12-17T10:00:00+00:00')));
        self::assertFalse($reset->hasExpiredAt(new DateTimeImmutable('2026-12-17T09:59:59+00:00')));
    }

    /**
     * A replayed link and a stale link must not be distinguishable by which
     * error arrives first, so "already used" is checked before "expired".
     */
    public function testSpentOutranksExpired(): void
    {
        $reset = $this->issue();
        $reset->consume(new DateTimeImmutable(self::ISSUED));

        $this->expectException(PasswordResetFailed::class);
        $this->expectExceptionMessage('already been used');

        $reset->consume(new DateTimeImmutable('2026-12-18T09:00:00+00:00'));
    }

    public function testItRemembersWhoItIsFor(): void
    {
        $userId = UserId::generate();

        $reset = PasswordReset::issue(
            PasswordResetId::generate(),
            $userId,
            OneTimeToken::generate(),
            new DateTimeImmutable(self::ISSUED),
        );

        self::assertTrue($reset->userId()->equals($userId));
    }

    public function testEachResetHasItsOwnIdentity(): void
    {
        self::assertNotSame($this->issue()->id()->value, $this->issue()->id()->value);
    }

    private function issue(?OneTimeToken $token = null): PasswordReset
    {
        return PasswordReset::issue(
            PasswordResetId::generate(),
            UserId::generate(),
            $token ?? OneTimeToken::generate(),
            new DateTimeImmutable(self::ISSUED),
        );
    }
}
