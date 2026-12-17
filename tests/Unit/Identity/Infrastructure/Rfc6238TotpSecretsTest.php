<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\SealedSecret;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Infrastructure\Totp\Base32;
use App\Identity\Infrastructure\Totp\Rfc6238TotpSecrets;
use App\Identity\Infrastructure\Totp\Totp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Rfc6238TotpSecrets::class)]
final class Rfc6238TotpSecretsTest extends TestCase
{
    private const int STEP = 58000000;

    private Rfc6238TotpSecrets $secrets;

    protected function setUp(): void
    {
        $this->secrets = new Rfc6238TotpSecrets(base64_encode(str_repeat('k', 32)), 'Live Auction');
    }

    public function testTheProvisioningUriSpellsOutEveryParameter(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));

        self::assertStringStartsWith('otpauth://totp/Live%20Auction:bidder%40example.com?', $secret->provisioningUri);
        self::assertStringContainsString('secret=' . $secret->sharedSecret, $secret->provisioningUri);
        self::assertStringContainsString('issuer=Live%20Auction', $secret->provisioningUri);

        // Left to defaults, an app that assumes something else produces codes
        // we will never accept, and the person blames their phone.
        self::assertStringContainsString('algorithm=SHA1', $secret->provisioningUri);
        self::assertStringContainsString('digits=6', $secret->provisioningUri);
        self::assertStringContainsString('period=30', $secret->provisioningUri);
    }

    public function testWhatIsStoredIsNotWhatIsShown(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));

        self::assertNotSame($secret->sharedSecret, $secret->sealed->value);
        self::assertStringNotContainsString($secret->sharedSecret, $secret->sealed->value);
        self::assertStringNotContainsString(Base32::decode($secret->sharedSecret), $secret->sealed->value);
    }

    public function testTwoEnrolmentsNeverShareASecret(): void
    {
        $one = $this->secrets->create(Email::fromString('one@example.com'));
        $two = $this->secrets->create(Email::fromString('two@example.com'));

        self::assertNotSame($one->sharedSecret, $two->sharedSecret);
    }

    public function testTheCurrentCodeIsFoundAtTheCurrentStep(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));

        $code = $this->codeAt($secret->sharedSecret, self::STEP);

        self::assertSame(self::STEP, $this->secrets->matchingStep($secret->sealed, $code, self::STEP, TwoFactor::WINDOW));
    }

    /**
     * A phone whose clock is up to one step out still works, and the step that
     * comes back is the one the code was really made at — not the one we were
     * standing on. That distinction is what stops the code being replayed.
     */
    public function testTheWindowReachesOneStepEitherWay(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));

        foreach ([-1, 0, 1] as $drift) {
            $code = $this->codeAt($secret->sharedSecret, self::STEP + $drift);

            self::assertSame(
                self::STEP + $drift,
                $this->secrets->matchingStep($secret->sealed, $code, self::STEP, TwoFactor::WINDOW),
            );
        }
    }

    public function testTwoStepsOutIsTooFar(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));

        foreach ([-2, 2] as $drift) {
            $code = $this->codeAt($secret->sharedSecret, self::STEP + $drift);

            self::assertNull($this->secrets->matchingStep($secret->sealed, $code, self::STEP, TwoFactor::WINDOW));
        }
    }

    public function testAWrongCodeMatchesNothing(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));

        self::assertNull($this->secrets->matchingStep($secret->sealed, '000000', self::STEP, TwoFactor::WINDOW));
    }

    /**
     * AES-GCM authenticates, so the wrong key does not quietly produce the
     * wrong secret and codes that silently never match — it fails loudly, which
     * is what a rotated key should look like.
     */
    public function testASecretSealedWithAnotherKeyRefusesToOpen(): void
    {
        $secret = $this->secrets->create(Email::fromString('bidder@example.com'));
        $other = new Rfc6238TotpSecrets(base64_encode(str_repeat('j', 32)), 'Live Auction');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not open with this key');

        $other->matchingStep($secret->sealed, '000000', self::STEP, TwoFactor::WINDOW);
    }

    public function testATamperedRowRefusesToOpen(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a sealed secret');

        $this->secrets->matchingStep(SealedSecret::fromString('not base64 at all'), '000000', self::STEP, 1);
    }

    public function testAKeyOfTheWrongLengthIsRefusedAtTheDoor(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('32 bytes');

        new Rfc6238TotpSecrets(base64_encode('too short'), 'Live Auction');
    }

    private function codeAt(string $sharedSecret, int $step): string
    {
        return Totp::codeAt(Base32::decode($sharedSecret), $step, TwoFactor::DIGITS);
    }
}
