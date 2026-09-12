<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Identity;

use App\Shared\Domain\Identity\AggregateId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

final readonly class TestAuctionId extends AggregateId
{
}

final readonly class TestUserId extends AggregateId
{
}

#[CoversClass(AggregateId::class)]
final class AggregateIdTest extends TestCase
{
    public function testGeneratedIdsAreValidUuids(): void
    {
        $id = TestAuctionId::generate();

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $id->value,
            'Version 7: time-ordered, so sequential writes stay in adjacent index pages.',
        );
    }

    /**
     * UUID v7 is time-ordered. Ids generated in sequence must sort in that
     * sequence — that is the property the bids table index relies on.
     */
    public function testGeneratedIdsAreMonotonic(): void
    {
        $ids = [];
        for ($i = 0; $i < 50; ++$i) {
            $ids[] = TestAuctionId::generate()->value;
        }

        $sorted = $ids;
        sort($sorted);

        self::assertSame($sorted, $ids);
    }

    public function testItRejectsGarbage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TestAuctionId::fromString('not-a-uuid');
    }

    /**
     * The whole reason typed ids exist: placeBid(AuctionId, UserId) must not
     * accept the same two strings in the wrong order.
     */
    public function testIdsOfDifferentTypesAreNeverEqual(): void
    {
        $raw = TestAuctionId::generate()->value;

        $auctionId = TestAuctionId::fromString($raw);
        $userId = TestUserId::fromString($raw);

        self::assertSame($auctionId->value, $userId->value);
        self::assertFalse($auctionId->equals($userId));
    }

    public function testSameTypeSameValueIsEqual(): void
    {
        $raw = TestAuctionId::generate()->value;

        self::assertTrue(TestAuctionId::fromString($raw)->equals(TestAuctionId::fromString($raw)));
        self::assertSame($raw, (string) TestAuctionId::fromString($raw));
    }
}
