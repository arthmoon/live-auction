<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Repository\TwoFactorRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Infrastructure\Totp\Base32;
use App\Identity\Infrastructure\Totp\Totp;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enrolment through the real stack: the sealing adapter, the JSON column that
 * holds the recovery codes, and the custom types in between.
 *
 * The code is computed here the way a phone would compute it — from the shared
 * secret the endpoint just handed over — so a disagreement between what we
 * publish in the provisioning URI and what we accept shows up as a failing
 * test rather than as a support ticket.
 */
final class TwoFactorTest extends WebTestCase
{
    private const string EMAIL = 'careful@example.com';

    private const string PASSWORD = 'a perfectly good password';

    /** @see RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    public function testEnrollingConfirmingAndSwitchingOffAgain(): void
    {
        $client = self::createClient();
        $token = $this->registerAndSignIn($client);

        $shared = $this->begin($client, $token);

        // Nothing is protecting anything until a code proves the phone agrees.
        self::assertFalse($this->stored()->isConfirmed());

        $codes = $this->confirm($client, $token, $this->codeNow($shared));
        self::assertCount(10, $codes);
        self::assertTrue($this->stored()->isConfirmed());
        self::assertSame(10, $this->stored()->recoveryCodes()->remaining());

        // The code that confirmed it is spent, so switching off needs the next
        // step's code — which is inside the window and ahead of what we have
        // already honoured. No waiting required, and no sleep() in a test.
        $this->request($client, 'DELETE', '/api/2fa', $token, ['code' => $this->codeNow($shared, +1)]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testTheSealedSecretInTheRowIsNotTheSecretOnThePhone(): void
    {
        $client = self::createClient();
        $token = $this->registerAndSignIn($client);

        $shared = $this->begin($client, $token);

        $sealed = $this->stored()->secret()->value;

        self::assertNotSame($shared, $sealed);
        self::assertStringNotContainsString($shared, $sealed);
        self::assertStringNotContainsString(Base32::decode($shared), $sealed);
    }

    public function testRecoveryCodesAreStoredHashedAndSurviveTheRoundTrip(): void
    {
        $client = self::createClient();
        $token = $this->registerAndSignIn($client);
        $shared = $this->begin($client, $token);

        $codes = $this->confirm($client, $token, $this->codeNow($shared));

        // Read back through the JSON column and the custom type, not from the
        // object that was just saved.
        $stored = $this->stored()->recoveryCodes();

        foreach ($codes as $code) {
            self::assertArrayNotHasKey($code, $stored->toArray());
        }

        self::assertSame(10, $stored->total());
    }

    public function testAWrongCodeConfirmsNothingAndSaysNothingUseful(): void
    {
        $client = self::createClient();
        $token = $this->registerAndSignIn($client);
        $this->begin($client, $token);

        $this->request($client, 'POST', '/api/2fa/enrolment/confirm', $token, ['code' => '000000']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');

        // One answer for wrong, spent and out of window — anything finer
        // describes the clock window to whoever is replaying codes.
        self::assertStringContainsString('not valid right now', (string) $client->getResponse()->getContent());
        self::assertFalse($this->stored()->isConfirmed());
    }

    public function testTheseEndpointsAreNotOpenToStrangers(): void
    {
        $client = self::createClient();

        $client->request('POST', '/api/2fa/enrolment');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function begin(KernelBrowser $client, string $token): string
    {
        $this->request($client, 'POST', '/api/2fa/enrolment', $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $payload = $this->json($client);
        self::assertArrayHasKey('sharedSecret', $payload);
        self::assertIsString($payload['sharedSecret']);

        return $payload['sharedSecret'];
    }

    /**
     * @return list<string>
     */
    private function confirm(KernelBrowser $client, string $token, string $code): array
    {
        $this->request($client, 'POST', '/api/2fa/enrolment/confirm', $token, ['code' => $code]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $payload = $this->json($client);
        self::assertArrayHasKey('recoveryCodes', $payload);
        self::assertIsArray($payload['recoveryCodes']);

        /** @var list<string> $codes */
        $codes = array_values($payload['recoveryCodes']);

        return $codes;
    }

    private function codeNow(string $sharedSecret, int $drift = 0): string
    {
        $step = Totp::stepAt(time(), TwoFactor::STEP_SECONDS) + $drift;

        return Totp::codeAt(Base32::decode($sharedSecret), $step, TwoFactor::DIGITS);
    }

    private function stored(): TwoFactor
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findByEmail(Email::fromString(self::EMAIL));
        self::assertNotNull($user);

        $twoFactors = self::getContainer()->get(TwoFactorRepository::class);
        self::assertInstanceOf(TwoFactorRepository::class, $twoFactors);

        $stored = $twoFactors->findForUser($user->id());
        self::assertNotNull($stored);

        return $stored;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(KernelBrowser $client, string $method, string $path, string $token, ?array $body = null): void
    {
        $client->request(
            $method,
            $path,
            server: self::JSON + ['HTTP_AUTHORIZATION' => 'Bearer ' . $token],
            content: null === $body ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function registerAndSignIn(KernelBrowser $client): string
    {
        $client->request('POST', '/api/register', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $client->request('POST', '/api/login', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $payload = $this->json($client);
        self::assertArrayHasKey('token', $payload);
        self::assertIsString($payload['token']);

        return $payload['token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $client): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
