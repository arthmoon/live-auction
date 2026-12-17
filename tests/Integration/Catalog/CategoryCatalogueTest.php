<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Catalog\Domain\Model\CategoryId;
use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\PlainPassword;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The catalogue through the real stack.
 *
 * Two things live only here. The query bus has never run before — every other
 * handler in the project is on the command bus, and a unit test calls a
 * handler directly, which proves nothing about Messenger finding it. And the
 * value objects go out to Postgres and come back through three custom types
 * that no unit test touches.
 */
final class CategoryCatalogueTest extends WebTestCase
{
    private const string ADMIN = 'curator@example.com';

    private const string BIDDER = 'visitor@example.com';

    private const string PASSWORD = 'a perfectly good password';

    /** @see \App\Tests\Integration\Identity\RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    public function testACuratorBuildsThreeLevelsAndAnyoneCanReadThem(): void
    {
        $client = self::createClient();
        $token = $this->signInAsAdmin($client);

        $watches = $this->create($client, $token, ['name' => 'Watches']);
        $wrist = $this->create($client, $token, ['name' => 'Wristwatches', 'parentId' => $watches]);
        $this->create($client, $token, ['name' => 'Chronographs', 'parentId' => $wrist]);

        // Reading needs no token at all: a catalogue nobody can see is not a
        // catalogue.
        $client->request('GET', '/api/catalog/categories');
        self::assertResponseIsSuccessful();

        $categories = $this->categories($client);
        self::assertCount(3, $categories);
        self::assertSame([0, 1, 2], array_column($categories, 'depth'));
        self::assertSame(['watches', 'wristwatches', 'chronographs'], array_column($categories, 'slug'));
    }

    public function testAFourthLevelIsRefused(): void
    {
        $client = self::createClient();
        $token = $this->signInAsAdmin($client);

        $id = $this->create($client, $token, ['name' => 'Watches']);
        $id = $this->create($client, $token, ['name' => 'Wristwatches', 'parentId' => $id]);
        $id = $this->create($client, $token, ['name' => 'Chronographs', 'parentId' => $id]);

        $this->post($client, '/api/catalog/categories', ['name' => 'Flyback', 'parentId' => $id], $token);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
    }

    /**
     * The value objects survive a round trip through Postgres and three custom
     * types, which is the one thing a unit test cannot say.
     */
    public function testWhatComesBackIsWhatWentIn(): void
    {
        $client = self::createClient();
        $token = $this->signInAsAdmin($client);

        $this->create($client, $token, ['name' => 'Watches & Clocks', 'slug' => 'horology']);

        $client->request('GET', '/api/catalog/categories');

        $categories = $this->categories($client);
        self::assertCount(1, $categories);
        self::assertSame('Watches & Clocks', $categories[0]['name'] ?? null);
        self::assertSame('horology', $categories[0]['slug'] ?? null);
        // Not `?? 'not null'`: the coalesce strips the very null being
        // asserted, which makes the assertion unsatisfiable by construction.
        self::assertArrayHasKey('parentId', $categories[0]);
        self::assertNull($categories[0]['parentId']);
    }

    public function testTwoCategoriesCannotShareAnAddress(): void
    {
        $client = self::createClient();
        $token = $this->signInAsAdmin($client);

        $this->create($client, $token, ['name' => 'Fine Art']);

        $this->post($client, '/api/catalog/categories', ['name' => 'Fine Art'], $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testRenamingKeepsTheAddress(): void
    {
        $client = self::createClient();
        $token = $this->signInAsAdmin($client);
        $id = $this->create($client, $token, ['name' => 'Watches']);

        $client->request('PATCH', '/api/catalog/categories/' . $id, server: self::JSON + [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], content: json_encode(['name' => 'Watches & Clocks'], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $client->request('GET', '/api/catalog/categories');
        $categories = $this->categories($client);

        self::assertSame('Watches & Clocks', $categories[0]['name'] ?? null);
        self::assertSame('watches', $categories[0]['slug'] ?? null, 'A printed link has to keep working.');
    }

    public function testABidderMayReadTheCatalogueAndNotShapeIt(): void
    {
        $client = self::createClient();
        $this->registerBidder($client);
        $token = $this->signIn($client, self::BIDDER);

        $this->post($client, '/api/catalog/categories', ['name' => 'Mine Now'], $token);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAStrangerMayNotShapeItEither(): void
    {
        $client = self::createClient();

        $this->post($client, '/api/catalog/categories', ['name' => 'Mine Now']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testRenamingSomethingThatIsNotThereIsAFourOhFour(): void
    {
        $client = self::createClient();
        $token = $this->signInAsAdmin($client);

        $client->request('PATCH', '/api/catalog/categories/' . CategoryId::generate()->value, server: self::JSON + [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], content: json_encode(['name' => 'Anything'], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @param array<string, string> $body
     */
    private function create(KernelBrowser $client, string $token, array $body): string
    {
        $this->post($client, '/api/catalog/categories', $body, $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $payload = $this->json($client);
        self::assertArrayHasKey('id', $payload);
        self::assertIsString($payload['id']);

        return $payload['id'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function categories(KernelBrowser $client): array
    {
        $payload = $this->json($client);
        self::assertArrayHasKey('categories', $payload);
        self::assertIsArray($payload['categories']);

        /** @var list<array<string, mixed>> $categories */
        $categories = array_values($payload['categories']);

        return $categories;
    }

    /**
     * Created through the repository, because nothing in the API grants a role
     * and nothing should: the circle of curators and sellers is closed by
     * design, and an endpoint that could widen it would be the hole.
     */
    private function signInAsAdmin(KernelBrowser $client): string
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        $hasher = self::getContainer()->get(PasswordHasher::class);
        self::assertInstanceOf(PasswordHasher::class, $hasher);

        $admin = User::register(
            UserId::generate(),
            Email::fromString(self::ADMIN),
            $hasher->hash(PlainPassword::fromString(self::PASSWORD)),
            Role::Admin,
            new DateTimeImmutable(),
        );
        $admin->confirmEmail(new DateTimeImmutable());

        $users->save($admin);

        return $this->signIn($client, self::ADMIN);
    }

    private function registerBidder(KernelBrowser $client): void
    {
        $this->post($client, '/api/register', ['email' => self::BIDDER, 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    private function signIn(KernelBrowser $client, string $email): string
    {
        $this->post($client, '/api/login', ['email' => $email, 'password' => self::PASSWORD]);

        self::assertResponseIsSuccessful();

        $payload = $this->json($client);
        self::assertArrayHasKey('token', $payload);
        self::assertIsString($payload['token']);

        return $payload['token'];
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

        $client->request('POST', $path, server: $server, content: null === $body ? '' : json_encode($body, JSON_THROW_ON_ERROR));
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
