<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\UserStatus;
use App\Identity\Domain\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The vertical slice, end to end: an address that has never been seen before
 * becomes a row, a token, and an authenticated request.
 *
 * Everything in between — the command bus, the XML mapping, the custom Doctrine
 * types, the security adapters — is exercised here and nowhere else. A unit
 * test cannot tell you that SimplifiedXmlDriver found the mapping file.
 */
final class RegistrationAndSignInTest extends WebTestCase
{
    private const string EMAIL = 'first.bidder@example.com';

    private const string PASSWORD = 'correct horse battery staple';

    /**
     * Symfony's JsonLoginAuthenticator only engages when the request actually
     * declares JSON. Omit this and the firewall ignores the request, the router
     * takes it, and the login route — which has no controller by design —
     * answers 404 "the route is wrongly configured". The message points at the
     * route; the fault is the missing header.
     */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    public function testAVisitorRegistersSignsInAndReachesTheirOwnProfile(): void
    {
        $client = self::createClient();

        $id = $this->register($client, self::EMAIL, self::PASSWORD);
        $token = $this->signIn($client, self::EMAIL, self::PASSWORD);

        $client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        self::assertResponseIsSuccessful();
        $me = $this->json($client);

        self::assertArrayHasKey('id', $me);
        self::assertArrayHasKey('email', $me);
        self::assertArrayHasKey('roles', $me);
        self::assertArrayHasKey('canBid', $me);
        self::assertIsArray($me['roles']);

        self::assertSame($id, $me['id']);
        self::assertSame(self::EMAIL, $me['email']);
        // These two used to disagree: the account held the bidder's role and
        // was flagged as unable to bid, and nothing read the flag. The role is
        // now what decides, so an unproved address does not hold it.
        self::assertNotContains('ROLE_BIDDER', $me['roles'], 'Not until the address is proved.');
        self::assertFalse($me['canBid'], 'An unverified address must not be allowed to bid yet.');
    }

    public function testTheStoredRowCarriesValueObjectsBackOutAgain(): void
    {
        $client = self::createClient();
        $this->register($client, self::EMAIL, self::PASSWORD);

        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        $user = $users->findByEmail(Email::fromString(self::EMAIL));

        self::assertNotNull($user, 'The custom Doctrine type must be able to query by Email, not only store it.');
        self::assertSame(self::EMAIL, $user->email()->value);
        self::assertSame(UserStatus::Pending, $user->status());
        self::assertStringNotContainsString(self::PASSWORD, $user->passwordHash()->value);
    }

    public function testTheSameAddressCannotBeRegisteredTwice(): void
    {
        $client = self::createClient();
        $this->register($client, self::EMAIL, self::PASSWORD);

        // Different spelling, same mailbox: the normalisation in Email is what
        // makes this a conflict rather than a second account.
        $client->request('POST', '/api/register', server: self::JSON, content: json_encode([
            'email' => strtoupper(self::EMAIL),
            'password' => self::PASSWORD,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');

        // The wording must not confirm that the address exists — that would
        // turn registration into a membership oracle.
        self::assertStringNotContainsString(self::EMAIL, (string) $client->getResponse()->getContent());
    }

    public function testTheProfileIsUnreachableWithoutAToken(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/me');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testSigningInWithTheWrongPasswordYieldsNoToken(): void
    {
        $client = self::createClient();
        $this->register($client, self::EMAIL, self::PASSWORD);

        $client->request('POST', '/api/login', server: self::JSON, content: json_encode([
            'email' => self::EMAIL,
            'password' => 'not the password',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertArrayNotHasKey('token', $this->json($client));
    }

    public function testAShortPasswordIsRefusedBeforeAnythingIsStored(): void
    {
        $client = self::createClient();

        $client->request('POST', '/api/register', server: self::JSON, content: json_encode([
            'email' => 'short@example.com',
            'password' => 'eleven_chr',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertNull($users->findByEmail(Email::fromString('short@example.com')));
    }

    private function register(KernelBrowser $client, string $email, string $password): string
    {
        $client->request('POST', '/api/register', server: self::JSON, content: json_encode([
            'email' => $email,
            'password' => $password,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $payload = $this->json($client);
        self::assertArrayHasKey('id', $payload);
        self::assertIsString($payload['id']);

        return $payload['id'];
    }

    private function signIn(KernelBrowser $client, string $email, string $password): string
    {
        $client->request('POST', '/api/login', server: self::JSON, content: json_encode([
            'email' => $email,
            'password' => $password,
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
