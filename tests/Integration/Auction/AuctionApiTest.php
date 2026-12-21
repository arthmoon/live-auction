<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auction;

use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Model\Schedule;
use App\Auction\Domain\Model\SellerId;
use App\Auction\Domain\Repository\AuctionRepository;
use App\Auction\Domain\Repository\LotClearanceRepository;
use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\PlainPassword;
use App\Identity\Domain\Model\Role;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\Auction\Terms;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * An auction through the firewall: the house schedules it, anyone may watch.
 */
final class AuctionApiTest extends WebTestCase
{
    private const string PASSWORD = 'a perfectly good password';

    /** @see \App\Tests\Integration\Identity\RegistrationAndSignInTest::JSON */
    private const array JSON = ['CONTENT_TYPE' => 'application/json'];

    public function testTheHouseSchedulesAnAuctionAndAnyoneCanWatchIt(): void
    {
        $client = self::createClient();
        $admin = $this->signIn($client, 'house@example.com', Role::Admin);
        $lotId = $this->aClearedLot();
        $startsAt = new DateTimeImmutable('+1 hour');
        $endsAt = new DateTimeImmutable('+2 hours');

        $this->post($client, '/api/auctions', [
            'lotId' => $lotId->value,
            'startsAt' => $startsAt->format(DATE_RFC3339_EXTENDED),
            'endsAt' => $endsAt->format(DATE_RFC3339_EXTENDED),
            'bidIncrementMinor' => 1000,
            'softClose' => ['windowSeconds' => 60, 'extensionSeconds' => 90],
        ], $admin);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->json($client)['id'] ?? null;
        self::assertIsString($id);

        // No token: watching is public.
        $before = new DateTimeImmutable();
        $client->request('GET', '/api/auctions/' . $id);
        $after = new DateTimeImmutable();

        self::assertResponseIsSuccessful();
        $snapshot = $this->json($client);
        self::assertSame($id, $snapshot['id'] ?? null);
        self::assertSame($lotId->value, $snapshot['lotId'] ?? null);
        self::assertSame('scheduled', $snapshot['status'] ?? null);
        self::assertSame(50000, $snapshot['startingPriceMinor'] ?? null);
        self::assertSame(1000, $snapshot['bidIncrementMinor'] ?? null);
        self::assertSame('EUR', $snapshot['currency'] ?? null);
        self::assertArrayNotHasKey('reservePriceMinor', $snapshot, 'Anyone may read this, so the reserve is not in it.');
        self::assertSame($startsAt->format(DATE_RFC3339_EXTENDED), $snapshot['startsAt'] ?? null);
        self::assertSame($endsAt->format(DATE_RFC3339_EXTENDED), $snapshot['endsAt'] ?? null);
        self::assertFalse($snapshot['takingBids'] ?? null);
        self::assertFalse($snapshot['ending'] ?? null);
        self::assertSame(['windowSeconds' => 60, 'extensionSeconds' => 90], $snapshot['softClose'] ?? null);

        // The whole reason the field exists: a client measures its own clock
        // against this, so it has to be our clock at the time of the answer.
        $serverTime = $snapshot['serverTime'] ?? null;
        self::assertIsString($serverTime);
        $at = new DateTimeImmutable($serverTime);
        self::assertGreaterThanOrEqual($before->modify('-1 second'), $at);
        self::assertLessThanOrEqual($after->modify('+1 second'), $at);
    }

    public function testASaleWithoutSoftCloseSaysSo(): void
    {
        $client = self::createClient();
        $admin = $this->signIn($client, 'house@example.com', Role::Admin);

        $this->post($client, '/api/auctions', $this->aRequestFor($this->aClearedLot()), $admin);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->json($client)['id'] ?? null;
        self::assertIsString($id);

        $client->request('GET', '/api/auctions/' . $id);

        self::assertArrayHasKey('softClose', $this->json($client));
        self::assertNull($this->json($client)['softClose']);
    }

    public function testOnlyTheHousePutsALotOnTheCalendar(): void
    {
        $client = self::createClient();
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);

        $this->post($client, '/api/auctions', $this->aRequestFor($this->aClearedLot()), $seller);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAVisitorCannotScheduleAnything(): void
    {
        $client = self::createClient();

        $this->post($client, '/api/auctions', $this->aRequestFor(LotId::generate()));

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testALotThatWasNeverApprovedIsRefused(): void
    {
        $client = self::createClient();
        $admin = $this->signIn($client, 'house@example.com', Role::Admin);

        $this->post($client, '/api/auctions', $this->aRequestFor(LotId::generate()), $admin);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('application/problem+json', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame('Auction refused', $this->json($client)['title'] ?? null);
    }

    public function testALotCannotBeScheduledTwice(): void
    {
        $client = self::createClient();
        $admin = $this->signIn($client, 'house@example.com', Role::Admin);
        $lotId = $this->aClearedLot();

        $this->post($client, '/api/auctions', $this->aRequestFor($lotId), $admin);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->post($client, '/api/auctions', $this->aRequestFor($lotId), $admin);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $detail = $this->json($client)['detail'] ?? null;
        self::assertIsString($detail);
        self::assertStringContainsString('has not finished', $detail);
    }

    /**
     * PHP's own parser would take "tomorrow", and would read a time without
     * an offset in whatever zone the server happens to be in.
     *
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('unreadableRequests')]
    public function testARequestThatCannotBeReadIsRefusedBeforeAnythingHappens(array $overrides): void
    {
        $client = self::createClient();
        $admin = $this->signIn($client, 'house@example.com', Role::Admin);

        $this->post($client, '/api/auctions', [...$this->aRequestFor($this->aClearedLot()), ...$overrides], $admin);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Invalid input', $this->json($client)['title'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableRequests(): iterable
    {
        yield 'a relative start' => [['startsAt' => 'tomorrow']];
        yield 'a start without an offset' => [['startsAt' => '2027-01-01T12:00:00']];
        yield 'a date and no time' => [['endsAt' => '2027-01-01']];
        yield 'an end that is not text' => [['endsAt' => 1_800_000_000]];
        yield 'a lot id that is not an id' => [['lotId' => 'the-ming-vase']];
        yield 'no increment' => [['bidIncrementMinor' => null]];
        yield 'an increment as text' => [['bidIncrementMinor' => '1000']];
        // Money arrives as minor units precisely so that no float is ever
        // involved, and this is where one would get back in. Not 1000.0:
        // json_encode drops a zero fraction unless told otherwise, so that
        // case sent a plain 1000 and tested nothing.
        yield 'an increment with a fraction' => [['bidIncrementMinor' => 1000.5]];
        yield 'a window in words' => [['softClose' => ['windowSeconds' => 'sixty', 'extensionSeconds' => 90]]];
    }

    public function testHalfASoftCloseRuleIsRefused(): void
    {
        $client = self::createClient();
        $admin = $this->signIn($client, 'house@example.com', Role::Admin);

        $this->post($client, '/api/auctions', [
            ...$this->aRequestFor($this->aClearedLot()),
            'softClose' => ['windowSeconds' => 60],
        ], $admin);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Auction refused', $this->json($client)['title'] ?? null);
    }

    #[DataProvider('auctionsThatAreNotThere')]
    public function testAskingAboutAnAuctionThatIsNotThere(string $id): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/auctions/' . $id);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('No such auction', $this->json($client)['title'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function auctionsThatAreNotThere(): iterable
    {
        yield 'a well-formed id nobody has' => ['01940000-0000-7000-8000-000000000000'];
        yield 'something that is not an id at all' => ['the-big-one'];
    }

    public function testABidderBidsAndEveryoneSeesTheNewPrice(): void
    {
        $client = self::createClient();
        $auctionId = $this->aLiveAuction();
        $bidder = $this->signIn($client, 'bidder@example.com', Role::Bidder);

        $this->post($client, '/api/auctions/' . $auctionId->value . '/bids', ['amountMinor' => 52500], $bidder);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $receipt = $this->json($client);
        self::assertIsString($receipt['bidId'] ?? null);
        self::assertSame(52500, $receipt['amountMinor'] ?? null);
        self::assertSame('EUR', $receipt['currency'] ?? null);
        self::assertSame(1, $receipt['sequence'] ?? null);
        self::assertIsString($receipt['endsAt'] ?? null);
        self::assertSame(53500, $receipt['minimumNextBidMinor'] ?? null);

        $client->request('GET', '/api/auctions/' . $auctionId->value);
        $snapshot = $this->json($client);
        self::assertSame(52500, $snapshot['currentPriceMinor'] ?? null);
        self::assertSame(1, $snapshot['bidCount'] ?? null);
        self::assertSame(53500, $snapshot['minimumBidMinor'] ?? null);
        self::assertArrayNotHasKey('leaderId', $snapshot, 'Who leads is an account; anyone may read this.');
    }

    /**
     * 409: the request was fine; the state of the auction is what said no.
     */
    public function testABidBelowTheMinimumIsRefusedWithTheMinimum(): void
    {
        $client = self::createClient();
        $auctionId = $this->aLiveAuction();
        $bidder = $this->signIn($client, 'bidder@example.com', Role::Bidder);

        $this->post($client, '/api/auctions/' . $auctionId->value . '/bids', ['amountMinor' => 49999], $bidder);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('application/problem+json', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame('Bid refused', $this->json($client)['title'] ?? null);
        $detail = $this->json($client)['detail'] ?? null;
        self::assertIsString($detail);
        self::assertStringContainsString('EUR 500.00', $detail);
    }

    public function testTheSellerCannotBidOnTheirOwnLot(): void
    {
        $client = self::createClient();
        $seller = $this->signIn($client, 'seller@example.com', Role::Seller);
        $sellerId = $this->idOf('seller@example.com');
        $auctionId = $this->aLiveAuction($sellerId);

        $this->post($client, '/api/auctions/' . $auctionId->value . '/bids', ['amountMinor' => 50000], $seller);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('A seller cannot bid on their own lot.', $this->json($client)['detail'] ?? null);
    }

    /**
     * May sign in, may look around, may not bid: an address nobody has
     * proved is an address nobody can be held to.
     */
    public function testAnAccountWithAnUnprovedAddressCannotBid(): void
    {
        $client = self::createClient();
        $auctionId = $this->aLiveAuction();
        $pending = $this->signIn($client, 'pending@example.com', Role::Bidder, verified: false);

        $this->post($client, '/api/auctions/' . $auctionId->value . '/bids', ['amountMinor' => 50000], $pending);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAVisitorCannotBid(): void
    {
        $client = self::createClient();
        $auctionId = $this->aLiveAuction();

        $this->post($client, '/api/auctions/' . $auctionId->value . '/bids', ['amountMinor' => 50000]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('unreadableBids')]
    public function testABidThatCannotBeReadIsRefusedBeforeAnythingHappens(array $body): void
    {
        $client = self::createClient();
        $auctionId = $this->aLiveAuction();
        $bidder = $this->signIn($client, 'bidder@example.com', Role::Bidder);

        $this->post($client, '/api/auctions/' . $auctionId->value . '/bids', $body, $bidder);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Invalid input', $this->json($client)['title'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableBids(): iterable
    {
        yield 'no amount' => [[]];
        yield 'an amount as text' => [['amountMinor' => '50000']];
        yield 'an amount with a fraction' => [['amountMinor' => 50000.5]];
    }

    #[DataProvider('auctionsThatAreNotThere')]
    public function testBiddingOnAnAuctionThatIsNotThere(string $id): void
    {
        $client = self::createClient();
        $bidder = $this->signIn($client, 'bidder@example.com', Role::Bidder);

        $this->post($client, '/api/auctions/' . $id . '/bids', ['amountMinor' => 50000], $bidder);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('No such auction', $this->json($client)['title'] ?? null);
    }

    /**
     * Opened an hour ago, ends in an hour: scheduled with a moment in the
     * past, which is the one way to have a live auction without waiting.
     */
    private function aLiveAuction(?string $sellerId = null): AuctionId
    {
        $auction = Auction::schedule(
            AuctionId::generate(),
            LotId::generate(),
            SaleTerms::of(
                null === $sellerId ? SellerId::generate() : SellerId::fromString($sellerId),
                Money::ofMinor(50000, 'EUR'),
                null,
            ),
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

    private function idOf(string $email): string
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findByEmail(Email::fromString($email));
        self::assertInstanceOf(User::class, $user);

        return $user->id()->value;
    }

    private function aClearedLot(): LotId
    {
        $lotId = LotId::generate();

        $clearances = self::getContainer()->get(LotClearanceRepository::class);
        self::assertInstanceOf(LotClearanceRepository::class, $clearances);
        $clearances->save(LotClearance::granted($lotId, Terms::any(), new DateTimeImmutable('-1 day')));

        return $lotId;
    }

    /**
     * @return array<string, mixed>
     */
    private function aRequestFor(LotId $lotId): array
    {
        return [
            'lotId' => $lotId->value,
            'startsAt' => new DateTimeImmutable('+1 hour')->format(DATE_RFC3339_EXTENDED),
            'endsAt' => new DateTimeImmutable('+2 hours')->format(DATE_RFC3339_EXTENDED),
            'bidIncrementMinor' => 1000,
        ];
    }

    private function signIn(KernelBrowser $client, string $email, Role $role, bool $verified = true): string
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
            if ($verified) {
                $user->confirmEmail(new DateTimeImmutable());
            }

            $users->save($user);
        }

        $this->post($client, '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();

        $token = $this->json($client)['token'] ?? null;
        self::assertIsString($token);

        return $token;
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

        // Bids require one; a fresh key per request is what a client that
        // never retries would send.
        if (str_ends_with($path, '/bids')) {
            $server['HTTP_IDEMPOTENCY_KEY'] = bin2hex(random_bytes(8));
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
