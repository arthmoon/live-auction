<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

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
 * A lot from draft to decision, through the firewall.
 *
 * Two things live only here. The lot endpoints have never run before — the
 * handlers were tested against in-memory repositories, which says nothing
 * about routes, roles, or Shared's AuthenticatedUser contract actually
 * resolving. And the aggregate goes through Postgres and five custom types.
 */
final class LotReviewTest extends WebTestCase
{
    private const string PASSWORD = 'a perfectly good password';

    /** @see \App\Tests\Integration\Identity\RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    private string $categoryId = '';

    public function testASellerDraftsSubmitsAndIsRejectedThenApproved(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $this->categoryId = $this->aCategory($client, $curator);
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);

        $lot = $this->draft($client, $seller);

        $mine = $this->lots($client, $seller, '/api/catalog/lots/mine');
        self::assertCount(1, $mine);
        self::assertSame('draft', $mine[0]['status'] ?? null);

        $this->post($client, '/api/catalog/lots/' . $lot . '/submission', null, $seller);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $queue = $this->lots($client, $curator, '/api/catalog/review-queue');
        self::assertCount(1, $queue);
        self::assertSame($lot, $queue[0]['id'] ?? null);

        $this->post($client, '/api/catalog/lots/' . $lot . '/rejection', [
            'reason' => 'The photographs do not show the damage described.',
        ], $curator);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $mine = $this->lots($client, $seller, '/api/catalog/lots/mine');
        self::assertCount(1, $mine);
        self::assertSame('rejected', $mine[0]['status'] ?? null);
        self::assertSame('The photographs do not show the damage described.', $mine[0]['rejectionReason'] ?? null);

        $this->revise($client, $seller, $lot);
        $this->post($client, '/api/catalog/lots/' . $lot . '/submission', null, $seller);

        $mine = $this->lots($client, $seller, '/api/catalog/lots/mine');
        self::assertCount(1, $mine);
        // Not `?? 'still there'`: the coalesce strips the very null being
        // asserted. PHPStan has now caught that twice in this suite.
        self::assertArrayHasKey('rejectionReason', $mine[0]);
        self::assertNull($mine[0]['rejectionReason'], 'A resubmission drops the old reason.');

        $this->post($client, '/api/catalog/lots/' . $lot . '/approval', null, $curator);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $mine = $this->lots($client, $seller, '/api/catalog/lots/mine');
        self::assertCount(1, $mine);
        self::assertSame('approved', $mine[0]['status'] ?? null);
    }

    /**
     * The value objects and the price survive Postgres and five custom types.
     */
    public function testWhatComesBackIsWhatWentIn(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $this->categoryId = $this->aCategory($client, $curator);
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);

        $this->draft($client, $seller);

        $mine = $this->lots($client, $seller, '/api/catalog/lots/mine');
        self::assertCount(1, $mine);
        self::assertSame('A perfectly good title', $mine[0]['title'] ?? null);
        self::assertSame(50000, $mine[0]['startingPriceMinor'] ?? null);
        self::assertSame(75000, $mine[0]['reservePriceMinor'] ?? null);
        self::assertSame('EUR', $mine[0]['currency'] ?? null);
    }

    public function testABidderCannotDraftALot(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $this->categoryId = $this->aCategory($client, $curator);
        $bidder = $this->signIn($client, 'bidder@example.com', Role::Bidder);

        $this->post($client, '/api/catalog/lots', $this->aLot(), $bidder);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * Not 403: telling them it is forbidden would confirm the lot is real,
     * which is a question a competitor should not be able to ask by trying ids.
     */
    public function testAnotherSellersLotIsSimplyNotThere(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $this->categoryId = $this->aCategory($client, $curator);
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);
        $lot = $this->draft($client, $seller);

        $stranger = $this->signIn($client, 'rival@example.com', Role::Seller);

        $this->post($client, '/api/catalog/lots/' . $lot . '/submission', null, $stranger);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testASellerSeesOnlyTheirOwnLots(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $this->categoryId = $this->aCategory($client, $curator);

        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);
        $this->draft($client, $seller);

        $other = $this->signIn($client, 'rival@example.com', Role::Seller);

        self::assertCount(0, $this->lots($client, $other, '/api/catalog/lots/mine'));
    }

    public function testACuratorWithdrawsSomebodyElsesLot(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $this->categoryId = $this->aCategory($client, $curator);
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);
        $lot = $this->draft($client, $seller);

        $client->request('DELETE', '/api/catalog/lots/' . $lot, server: self::JSON + [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $curator,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $mine = $this->lots($client, $seller, '/api/catalog/lots/mine');
        self::assertCount(1, $mine);
        self::assertSame('withdrawn', $mine[0]['status'] ?? null);
    }

    public function testALotCannotBeFiledUnderACategoryWithChildren(): void
    {
        $client = self::createClient();
        $curator = $this->signIn($client, 'curator@example.com', Role::Admin);
        $parent = $this->aCategory($client, $curator);
        $this->post($client, '/api/catalog/categories', ['name' => 'Wristwatches', 'parentId' => $parent], $curator);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->categoryId = $parent;
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);

        $this->post($client, '/api/catalog/lots', $this->aLot(), $seller);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheReviewQueueIsNotForSellers(): void
    {
        $client = self::createClient();
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);

        $client->request('GET', '/api/catalog/review-queue', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $seller]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function aCategory(KernelBrowser $client, string $curator): string
    {
        $this->post($client, '/api/catalog/categories', ['name' => 'Watches'], $curator);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $payload = $this->json($client);
        self::assertArrayHasKey('id', $payload);
        self::assertIsString($payload['id']);

        return $payload['id'];
    }

    private function draft(KernelBrowser $client, string $seller): string
    {
        $this->post($client, '/api/catalog/lots', $this->aLot(), $seller);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $payload = $this->json($client);
        self::assertArrayHasKey('id', $payload);
        self::assertIsString($payload['id']);

        return $payload['id'];
    }

    private function revise(KernelBrowser $client, string $seller, string $lot): void
    {
        $client->request('PUT', '/api/catalog/lots/' . $lot, server: self::JSON + [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $seller,
        ], content: json_encode([
            'categoryId' => $this->categoryId,
            'title' => 'A rather better title',
            'description' => 'A description that says more than the last one did.',
            'startingPriceMinor' => 60000,
            'currency' => 'EUR',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * @return array<string, mixed>
     */
    private function aLot(): array
    {
        return [
            'categoryId' => $this->categoryId,
            'title' => 'A perfectly good title',
            'description' => 'Long enough to be a description.',
            'startingPriceMinor' => 50000,
            'currency' => 'EUR',
            'reservePriceMinor' => 75000,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lots(KernelBrowser $client, string $token, string $path): array
    {
        $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();

        $payload = $this->json($client);
        self::assertArrayHasKey('lots', $payload);
        self::assertIsArray($payload['lots']);

        /** @var list<array<string, mixed>> $lots */
        $lots = array_values($payload['lots']);

        return $lots;
    }

    /**
     * Roles are granted through the repository, because nothing in the API
     * grants one and nothing should: the circle of sellers is closed by
     * design, and an endpoint that could widen it would be the hole.
     */
    private function signIn(KernelBrowser $client, string $email, Role $role): string
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        if (!$users->findByEmail(Email::fromString($email)) instanceof User) {
            $hasher = self::getContainer()->get(PasswordHasher::class);
            self::assertInstanceOf(PasswordHasher::class, $hasher);

            $user = User::register(
                UserId::generate(),
                Email::fromString($email),
                $hasher->hash(PlainPassword::fromString(self::PASSWORD)),
                $role,
                new DateTimeImmutable(),
            );
            $user->confirmEmail(new DateTimeImmutable());

            $users->save($user);
        }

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
