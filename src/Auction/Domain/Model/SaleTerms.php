<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Shared\Domain\Money\Money;
use InvalidArgumentException;
use JsonException;
use Stringable;

/**
 * What the seller asked for and the curator approved: who is selling, where
 * bidding starts, and the price below which the lot does not sell.
 *
 * These belong to the lot and are decided in Catalog. Auction holds a copy,
 * because an auction is run on the terms that were approved for it and has
 * no way to look them up later — and because terms that could change under a
 * running auction would not be terms.
 *
 * They arrive from another context, so they are checked again here. Catalog
 * validates them too; that is its rule about its own data, and this is ours
 * about what we are prepared to sell on.
 */
final readonly class SaleTerms implements Stringable
{
    private function __construct(
        public SellerId $sellerId,
        public Money $startingPrice,
        public ?Money $reservePrice,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public static function of(SellerId $sellerId, Money $startingPrice, ?Money $reservePrice): self
    {
        if (!$startingPrice->isPositive()) {
            throw new InvalidArgumentException('A sale has to start above nothing.');
        }

        if ($reservePrice instanceof Money) {
            // Checked before the comparison below, which would otherwise fail
            // inside the money library with a message about currencies
            // rather than about a sale.
            if ($reservePrice->currency() !== $startingPrice->currency()) {
                throw new InvalidArgumentException('A reserve is set in the currency the lot is sold in.');
            }

            if ($reservePrice->isLessThan($startingPrice)) {
                throw new InvalidArgumentException('A reserve below the starting price is met by the first bid, which makes it no reserve at all.');
            }
        }

        return new self($sellerId, $startingPrice, $reservePrice);
    }

    /**
     * From the shape these terms have on the wire and in storage, which is
     * deliberately one shape: the names in catalog.lot_approved.
     *
     * Strict about types. A price that arrives as "50000" rather than 50000
     * is a publisher that has changed something, and the place to find that
     * out is here, loudly, not three steps later as an auction that starts
     * at the wrong amount.
     *
     * @param array<mixed> $data
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $sellerId = $data['sellerId'] ?? null;
        $currency = $data['currency'] ?? null;
        $startingPrice = $data['startingPriceMinor'] ?? null;
        $reservePrice = $data['reservePriceMinor'] ?? null;

        if (!\is_string($sellerId) || !\is_string($currency) || !\is_int($startingPrice)) {
            throw new InvalidArgumentException('Terms of sale name a seller, a currency and a starting price in minor units.');
        }

        if (null !== $reservePrice && !\is_int($reservePrice)) {
            throw new InvalidArgumentException('A reserve, when there is one, is a whole number of minor units.');
        }

        return self::of(
            SellerId::fromString($sellerId),
            Money::ofMinor($startingPrice, $currency),
            null === $reservePrice ? null : Money::ofMinor($reservePrice, $currency),
        );
    }

    /**
     * @return array{sellerId: string, startingPriceMinor: int, currency: string, reservePriceMinor: ?int}
     */
    public function toArray(): array
    {
        return [
            'sellerId' => $this->sellerId->value,
            'startingPriceMinor' => $this->startingPrice->minorAmount(),
            'currency' => $this->startingPrice->currency(),
            'reservePriceMinor' => $this->reservePrice?->minorAmount(),
        ];
    }

    /**
     * One column, for the same reason as the soft-close rule: nothing ever
     * queries a clearance by its price, and four nullable columns would be
     * four chances to hold half a set of terms.
     */
    public function __toString(): string
    {
        return json_encode($this->toArray(), \JSON_THROW_ON_ERROR);
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function fromString(string $value): self
    {
        try {
            $data = json_decode($value, true, flags: \JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Stored terms of sale are not readable.', previous: $e);
        }

        if (!\is_array($data)) {
            throw new InvalidArgumentException('Stored terms of sale are not readable.');
        }

        return self::fromArray($data);
    }
}
