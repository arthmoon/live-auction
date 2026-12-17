<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Infrastructure\Totp\Base32;
use App\Identity\Infrastructure\Totp\Totp;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing in when a second factor is in the way, through the real firewall.
 *
 * The parts a unit test cannot reach are all here: that our success handler
 * actually replaced lexik's, that the challenge survives a round trip through
 * the database, and that the token minted at the end is one the api firewall
 * accepts.
 */
final class TwoFactorSignInTest extends WebTestCase
{
    private const string EMAIL = 'two.factor@example.com';

    private const string PASSWORD = 'a perfectly good password';

    /** @see RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    /**
     * Steps, relative to the moment of the call.
     *
     * Replay protection means a code is only honoured if its step is later
     * than the last one accepted, and the window only reaches one step either
     * way — so an account gets exactly two usable TOTP codes inside any thirty
     * seconds, and they have to be spent in this order. Everything else here
     * goes in through a recovery code. Sleeping for half a minute to get a
     * third would be testing the clock.
     */
    private const int ENROLMENT = -1;

    private const int SIGN_IN = 1;

    /**
     * The regression that matters most: nothing above may make an ordinary
     * sign-in any harder.
     */
    public function testAnAccountWithoutASecondFactorStillSignsInWithOneStep(): void
    {
        $client = self::createClient();
        $this->register($client);

        $payload = $this->signIn($client);

        self::assertArrayHasKey('token', $payload);
        self::assertArrayNotHasKey('twoFactorRequired', $payload);
    }

    public function testThePasswordAloneNoLongerFinishesASignIn(): void
    {
        $client = self::createClient();
        $shared = $this->enrol($client);

        $payload = $this->signIn($client);

        self::assertArrayNotHasKey('token', $payload, 'The password must stop being the whole sign-in.');
        self::assertTrue($payload['twoFactorRequired'] ?? null);
        self::assertArrayHasKey('challenge', $payload);

        $token = $this->complete($client, $this->challengeFrom($payload), ['code' => $this->code($shared, self::SIGN_IN)]);

        $client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
    }

    /**
     * The challenge is not a token in disguise: nothing else accepts it.
     */
    public function testTheChallengeOpensNothingByItself(): void
    {
        $client = self::createClient();
        $this->enrol($client);

        $challenge = $this->challengeFrom($this->signIn($client));

        $client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $challenge]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAWrongCodeSpendsTheChallengeAsWellAsTheAttempt(): void
    {
        $client = self::createClient();
        $shared = $this->enrol($client);
        $challenge = $this->challengeFrom($this->signIn($client));

        $this->post($client, '/api/login/2fa', ['challenge' => $challenge, 'code' => '000000']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // The right code on the same challenge is too late: one challenge, one
        // attempt, or five tries per account becomes five per challenge.
        $this->post($client, '/api/login/2fa', ['challenge' => $challenge, 'code' => $this->code($shared, self::SIGN_IN)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testARecoveryCodeGetsYouIn(): void
    {
        $client = self::createClient();
        $this->enrol($client);
        $codes = $this->codesFrom($client);
        self::assertCount(10, $codes);

        $challenge = $this->challengeFrom($this->signIn($client));

        $token = $this->complete($client, $challenge, ['recoveryCode' => $codes[0]]);

        $client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
    }

    public function testARecoveryCodeIsGoodOnlyOnce(): void
    {
        $client = self::createClient();
        $this->enrol($client);
        $codes = $this->codesFrom($client);
        self::assertCount(10, $codes);

        $this->complete($client, $this->challengeFrom($this->signIn($client)), ['recoveryCode' => $codes[0]]);

        $this->post($client, '/api/login/2fa', [
            'challenge' => $this->challengeFrom($this->signIn($client)),
            'recoveryCode' => $codes[0],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testANewListOfRecoveryCodesRetiresTheOldOne(): void
    {
        $client = self::createClient();
        $shared = $this->enrol($client);
        $old = $this->codesFrom($client);
        self::assertCount(10, $old);

        // In through a recovery code, so that the one remaining TOTP step can
        // be spent on the thing this test is about.
        $token = $this->complete($client, $this->challengeFrom($this->signIn($client)), ['recoveryCode' => $old[1]]);

        $this->post($client, '/api/2fa/recovery-codes', ['code' => $this->code($shared, self::SIGN_IN)], $token);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $fresh = $this->codesFrom($client);
        self::assertCount(10, $fresh);
        self::assertNotContains($old[0], $fresh);

        $this->post($client, '/api/login/2fa', [
            'challenge' => $this->challengeFrom($this->signIn($client)),
            'recoveryCode' => $old[0],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testFiveWrongCodesLockTheAccountOut(): void
    {
        $client = self::createClient();
        $shared = $this->enrol($client);

        for ($attempt = 0; $attempt < TwoFactor::MAX_FAILURES; ++$attempt) {
            $this->post($client, '/api/login/2fa', [
                'challenge' => $this->challengeFrom($this->signIn($client)),
                'code' => '000000',
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // A fresh challenge and the right code, and still no.
        $this->post($client, '/api/login/2fa', [
            'challenge' => $this->challengeFrom($this->signIn($client)),
            'code' => $this->code($shared, self::SIGN_IN),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    /**
     * Registers, signs in, enrols and confirms. Returns the shared secret, so
     * the test can produce codes the way a phone would.
     */
    private function enrol(KernelBrowser $client): string
    {
        $this->register($client);

        $payload = $this->signIn($client);
        self::assertArrayHasKey('token', $payload);
        self::assertIsString($payload['token']);

        $this->post($client, '/api/2fa/enrolment', null, $payload['token']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $begun = $this->json($client);
        self::assertArrayHasKey('sharedSecret', $begun);
        self::assertIsString($begun['sharedSecret']);

        $this->post($client, '/api/2fa/enrolment/confirm', ['code' => $this->code($begun['sharedSecret'], self::ENROLMENT)], $payload['token']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $begun['sharedSecret'];
    }

    /**
     * @return list<string>
     */
    private function codesFrom(KernelBrowser $client): array
    {
        $payload = $this->json($client);
        self::assertArrayHasKey('recoveryCodes', $payload);
        self::assertIsArray($payload['recoveryCodes']);

        /** @var list<string> $codes */
        $codes = array_values($payload['recoveryCodes']);

        return $codes;
    }

    /**
     * @param array<string, string> $credential
     */
    private function complete(KernelBrowser $client, string $challenge, array $credential): string
    {
        $this->post($client, '/api/login/2fa', ['challenge' => $challenge] + $credential);

        self::assertResponseIsSuccessful();

        $payload = $this->json($client);
        self::assertArrayHasKey('token', $payload);
        self::assertIsString($payload['token']);

        return $payload['token'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function challengeFrom(array $payload): string
    {
        self::assertArrayHasKey('challenge', $payload);
        self::assertIsString($payload['challenge']);

        return $payload['challenge'];
    }

    /**
     * Computed from the clock at the moment of the call, the way a phone would,
     * so a step boundary crossing mid-test cannot push a code out of the
     * window.
     */
    private function code(string $sharedSecret, int $step): string
    {
        return Totp::codeAt(
            Base32::decode($sharedSecret),
            Totp::stepAt(time(), TwoFactor::STEP_SECONDS) + $step,
            TwoFactor::DIGITS,
        );
    }

    private function register(KernelBrowser $client): void
    {
        $this->post($client, '/api/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /**
     * @return array<string, mixed>
     */
    private function signIn(KernelBrowser $client): array
    {
        $this->post($client, '/api/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);

        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function post(KernelBrowser $client, string $path, ?array $body = null, ?string $token = null): void
    {
        $server = self::JSON;

        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $client->request(
            'POST',
            $path,
            server: $server,
            content: null === $body ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        );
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
