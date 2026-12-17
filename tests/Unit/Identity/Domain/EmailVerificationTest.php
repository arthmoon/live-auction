<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Exception\VerificationFailed;
use App\Identity\Domain\Model\EmailVerification;
use App\Identity\Domain\Model\EmailVerificationId;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Model\VerificationToken;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EmailVerification::class)]
#[CoversClass(VerificationFailed::class)]
final class EmailVerificationTest extends TestCase
{
    private const string ISSUED = '2026-12-16T09:00:00+00:00';

    public function testItIsIssuedUnspentAndExpiringAfterItsLifetime(): void
    {
        $verification = $this->issue();

        self::assertFalse($verification->isConsumed());
        self::assertNull($verification->consumedAt());
        self::assertSame('2026-12-17T09:00:00+00:00', $verification->expiresAt()->format(DATE_RFC3339));
    }

    public function testItStoresTheHashAndNotTheToken(): void
    {
        $token = VerificationToken::generate();

        $verification = EmailVerification::issue(
            EmailVerificationId::generate(),
            UserId::generate(),
            $token,
            new DateTimeImmutable(self::ISSUED),
        );

        self::assertTrue($verification->tokenHash()->equals($token->hash()));
        self::assertNotSame($token->value, $verification->tokenHash()->value);
    }

    public function testConsumingMarksTheMoment(): void
    {
        $verification = $this->issue();
        $at = new DateTimeImmutable('2026-12-16T10:00:00+00:00');

        $verification->consume($at);

        self::assertTrue($verification->isConsumed());
        self::assertSame($at->format(DATE_RFC3339), $verification->consumedAt()?->format(DATE_RFC3339));
    }

    /**
     * A link that still works after it has been used is an account takeover
     * waiting for someone to read an old inbox.
     */
    public function testItCannotBeSpentTwice(): void
    {
        $verification = $this->issue();
        $verification->consume(new DateTimeImmutable('2026-12-16T10:00:00+00:00'));

        $this->expectException(VerificationFailed::class);
        $this->expectExceptionMessage('already been used');

        $verification->consume(new DateTimeImmutable('2026-12-16T11:00:00+00:00'));
    }

    public function testAnExpiredVerificationIsRefused(): void
    {
        $verification = $this->issue();

        $this->expectException(VerificationFailed::class);
        $this->expectExceptionMessage('expired');

        $verification->consume(new DateTimeImmutable('2026-12-17T09:00:01+00:00'));
    }

    /**
     * The boundary is inclusive: arriving exactly at expiry is too late. The
     * other choice gives a token one more instant of life, which costs nothing
     * until it is the instant someone argues about.
     */
    public function testExpiryIsInclusiveOfItsOwnMoment(): void
    {
        $verification = $this->issue();

        self::assertFalse($verification->hasExpiredAt(new DateTimeImmutable('2026-12-17T08:59:59+00:00')));
        self::assertTrue($verification->hasExpiredAt(new DateTimeImmutable('2026-12-17T09:00:00+00:00')));
    }

    /**
     * Order matters: a verification that is both spent and expired reports
     * being spent, because that is the fact the operator needs when reading a
     * support ticket.
     */
    public function testBeingSpentOutranksBeingExpired(): void
    {
        $verification = $this->issue();
        $verification->consume(new DateTimeImmutable('2026-12-16T10:00:00+00:00'));

        $this->expectExceptionMessage('already been used');

        $verification->consume(new DateTimeImmutable('2030-01-01T00:00:00+00:00'));
    }

    public function testItRemembersWhoAndWhen(): void
    {
        $userId = UserId::generate();
        $id = EmailVerificationId::generate();

        $verification = EmailVerification::issue($id, $userId, VerificationToken::generate(), new DateTimeImmutable(self::ISSUED));

        self::assertTrue($verification->id()->equals($id));
        self::assertTrue($verification->userId()->equals($userId));
        self::assertSame(self::ISSUED, $verification->issuedAt()->format(DATE_RFC3339));
    }

    private function issue(): EmailVerification
    {
        return EmailVerification::issue(
            EmailVerificationId::generate(),
            UserId::generate(),
            VerificationToken::generate(),
            new DateTimeImmutable(self::ISSUED),
        );
    }
}
