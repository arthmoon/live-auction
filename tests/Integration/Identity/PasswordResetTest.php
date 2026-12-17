<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email as MimeEmail;

/**
 * The reset, end to end, including the one part a unit test cannot reach: the
 * link in the message. The token is pulled back out of the mail that was
 * actually built, so the mailer adapter, the token encoding and the endpoint
 * have to agree on the same string.
 */
final class PasswordResetTest extends WebTestCase
{
    private const string EMAIL = 'forgetful@example.com';

    private const string OLD_PASSWORD = 'the one they forgot';

    private const string NEW_PASSWORD = 'the one they will remember';

    /** @see RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    public function testAForgottenPasswordIsReplacedByFollowingTheLink(): void
    {
        $client = self::createClient();
        $this->register($client);

        $token = $this->requestReset($client);

        $client->request('POST', '/api/password/reset', server: self::JSON, content: json_encode([
            'token' => $token,
            'password' => self::NEW_PASSWORD,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertEmpty($client->getResponse()->getContent());

        self::assertNull($this->signIn($client, self::OLD_PASSWORD), 'The old password must stop working.');
        self::assertNotNull($this->signIn($client, self::NEW_PASSWORD));
    }

    public function testTheLinkIsSpentAfterOneUse(): void
    {
        $client = self::createClient();
        $this->register($client);
        $token = $this->requestReset($client);

        $this->reset($client, $token, self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->reset($client, $token, 'a third password here');

        self::assertResponseStatusCodeSame(Response::HTTP_GONE);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
    }

    public function testAnUnknownTokenIsAnsweredExactlyLikeASpentOne(): void
    {
        $client = self::createClient();
        $this->register($client);
        $token = $this->requestReset($client);

        $this->reset($client, $token, self::NEW_PASSWORD);
        $this->reset($client, $token, 'a third password here');
        $spent = (string) $client->getResponse()->getContent();

        $this->reset($client, 'nFz9NotATokenAtAll', self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(Response::HTTP_GONE);
        self::assertSame($spent, (string) $client->getResponse()->getContent());
    }

    /**
     * The endpoint is open to anyone, so its answer must be the same whether or
     * not the address is registered.
     */
    public function testAskingAboutAnUnknownAddressLooksIdentical(): void
    {
        $client = self::createClient();
        $this->register($client);

        $client->request('POST', '/api/password/forgot', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
        ], JSON_THROW_ON_ERROR));
        $known = $client->getResponse();

        $client->request('POST', '/api/password/forgot', server: self::JSON, content: json_encode([
            'email' => 'nobody@example.com',
        ], JSON_THROW_ON_ERROR));
        $unknown = $client->getResponse();

        self::assertSame(Response::HTTP_ACCEPTED, $known->getStatusCode());
        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        self::assertSame($known->getContent(), $unknown->getContent());
        self::assertCount(0, self::getMailerMessages(), 'Nothing may be sent to an address with no account.');
    }

    public function testATooShortPasswordIsRefusedAndTheLinkSurvives(): void
    {
        $client = self::createClient();
        $this->register($client);
        $token = $this->requestReset($client);

        $this->reset($client, $token, 'too short');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->reset($client, $token, self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * Proving you can read the mailbox is not the same proof as confirming the
     * address, and the two flows must not quietly become one.
     */
    public function testResettingDoesNotVerifyTheAddress(): void
    {
        $client = self::createClient();
        $this->register($client);
        $this->reset($client, $this->requestReset($client), self::NEW_PASSWORD);

        $token = $this->signIn($client, self::NEW_PASSWORD);
        self::assertNotNull($token);

        $client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        self::assertResponseIsSuccessful();
        /** @var array{canBid?: mixed} $me */
        $me = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($me['canBid'] ?? null, 'A reset must not stand in for confirming the address.');
    }

    private function register(KernelBrowser $client): void
    {
        $client->request('POST', '/api/register', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
            'password' => self::OLD_PASSWORD,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertNotNull($users->findByEmail(Email::fromString(self::EMAIL)));
    }

    /**
     * Asks for the link and reads the token back out of the message, which is
     * the only place it ever exists in plaintext.
     */
    private function requestReset(KernelBrowser $client): string
    {
        $client->request('POST', '/api/password/forgot', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);

        $messages = self::getMailerMessages();
        self::assertCount(1, $messages);

        // reset() rather than [0]: getMailerMessages() is typed as an array,
        // not a list, so nothing promises the first key is zero.
        $message = reset($messages);
        self::assertInstanceOf(MimeEmail::class, $message);

        $body = (string) $message->getTextBody();
        self::assertSame(1, preg_match('#/reset-password\?token=([A-Za-z0-9_-]+)#', $body, $matches));

        return $matches[1];
    }

    private function reset(KernelBrowser $client, string $token, string $password): void
    {
        $client->request('POST', '/api/password/reset', server: self::JSON, content: json_encode([
            'token' => $token,
            'password' => $password,
        ], JSON_THROW_ON_ERROR));
    }

    private function signIn(KernelBrowser $client, string $password): ?string
    {
        $client->request('POST', '/api/login', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
            'password' => $password,
        ], JSON_THROW_ON_ERROR));

        if (Response::HTTP_OK !== $client->getResponse()->getStatusCode()) {
            return null;
        }

        /** @var array{token?: mixed} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return \is_string($payload['token'] ?? null) ? $payload['token'] : null;
    }
}
