<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SellerId;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\PlainPassword;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Domain\Money\Money;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A bid sent twice is answered twice and taken once.
 *
 * What this cannot show is two copies arriving at the same instant: one test
 * process sends one request at a time. That case rests on Postgres making the
 * second insert of a key wait for the first, and is checked by the race
 * script, with separate processes and connections.
 */
final class BidIdempotencyTest extends WebTestCase
{
    private const string PASSWORD = 'a perfectly good password';

    /** @see \App\Tests\Integration\Identity\RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    public function testTheSameBidSentAgainGetsTheSameAnswerAndIsTakenOnce(): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $auction, 52500, 'first-try', $token);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = (string) $client->getResponse()->getContent();
        self::assertNull($client->getResponse()->headers->get('Idempotent-Replayed'));

        $this->bid($client, $auction, 52500, 'first-try', $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($first, (string) $client->getResponse()->getContent(), 'The same bytes, not merely the same meaning.');
        self::assertSame('true', $client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame(1, $this->bidsOn($auction));
    }

    /**
     * Without the key, the retry of a bid that went through would be told
     * "you are already the highest bidder" — true, and no help to somebody
     * who does not know their first bid arrived.
     */
    public function testWithAFreshKeyTheSameBidIsANewBid(): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $auction, 52500, 'one', $token);
        $this->bid($client, $auction, 52500, 'two', $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(1, $this->bidsOn($auction));
    }

    /**
     * A refusal is an answer, and is kept. The auction moves on in between —
     * the same amount would now be refused for a different reason, or taken —
     * and the replay still says what was said the first time.
     */
    public function testARefusalIsRepeatedNotReconsidered(): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $auction, 49999, 'too-low', $token);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $refusal = (string) $client->getResponse()->getContent();

        $rival = $this->signIn($client, 'rival@example.com');
        $this->bid($client, $auction, 50000, 'rival-bid', $rival);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->bid($client, $auction, 49999, 'too-low', $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame($refusal, (string) $client->getResponse()->getContent());
        self::assertSame('application/problem+json', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame('true', $client->getResponse()->headers->get('Idempotent-Replayed'));
    }

    /**
     * Answering with the stored response would tell the client its new
     * request had succeeded when it was never run.
     */
    public function testAKeyReusedForADifferentBidIsRefused(): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $auction, 52500, 'reused', $token);
        $this->bid($client, $auction, 60000, 'reused', $token);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('different request', (string) $client->getResponse()->getContent());
        self::assertSame(1, $this->bidsOn($auction));
    }

    public function testAKeyReusedOnAnotherAuctionIsADifferentRequestToo(): void
    {
        $client = self::createClient();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $this->aLiveAuction(), 52500, 'reused', $token);
        $this->bid($client, $this->aLiveAuction(), 52500, 'reused', $token);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Keys belong to an account. Otherwise a key seen or guessed would replay
     * somebody else's request — and hand over somebody else's answer.
     */
    public function testTwoAccountsMayUseTheSameKeyWithoutMeetingEachOther(): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $first = $this->signIn($client, 'bidder@example.com');
        $second = $this->signIn($client, 'rival@example.com');

        $this->bid($client, $auction, 50000, 'same-key', $first);
        $this->bid($client, $auction, 51000, 'same-key', $second);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertNull($client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame(2, $this->bidsOn($auction));
    }

    #[DataProvider('unusableKeys')]
    public function testABidWithoutAUsableKeyIsNotRun(?string $key): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $auction, 52500, $key, $token);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame(0, $this->bidsOn($auction));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function unusableKeys(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => [''];
        yield 'with a space' => ['two words'];
        yield 'too long' => [str_repeat('k', 256)];
    }

    public function testTheLongestKeyIsAccepted(): void
    {
        $client = self::createClient();
        $auction = $this->aLiveAuction();
        $token = $this->signIn($client, 'bidder@example.com');

        $this->bid($client, $auction, 52500, str_repeat('k', 255), $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    private function bid(KernelBrowser $client, AuctionId $auction, int $amountMinor, ?string $key, string $token): void
    {
        $server = self::JSON + ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];

        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        $client->request(
            'POST',
            '/api/auctions/' . $auction->value . '/bids',
            server: $server,
            content: json_encode(['amountMinor' => $amountMinor], JSON_THROW_ON_ERROR),
        );
    }

    private function bidsOn(AuctionId $auction): int
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $count = $connection->fetchOne('SELECT COUNT(*) FROM auction_bids WHERE auction_id = ?', [$auction->value]);
        self::assertIsInt($count);

        return $count;
    }

    private function aLiveAuction(): AuctionId
    {
        $auction = Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            SaleTerms::of(SellerId::generate(), Money::ofMinor(50000, 'EUR'), null),
            Money::ofMinor(1000, 'EUR'),
            Schedule::from(new DateTimeImmutable('-1 hour'), new DateTimeImmutable('+1 hour')),
            null,
            new DateTimeImmutable('-2 hours'),
        );
        $auction->start(new DateTimeImmutable('-1 hour'));

        $auctions = self::getContainer()->get(AuctionRepository::class);
        self::assertInstanceOf(AuctionRepository::class, $auctions);
        $auctions->save($auction);

        return $auction->id();
    }

    private function signIn(KernelBrowser $client, string $email): string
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
                Role::Bidder,
                new DateTimeImmutable(),
            );
            $user->confirmEmail(new DateTimeImmutable());
            $users->save($user);
        }

        $client->request('POST', '/api/login', server: self::JSON, content: json_encode(['email' => $email, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $token = $body['token'] ?? null;
        self::assertIsString($token);

        return $token;
    }
}
