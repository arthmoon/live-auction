<?php

declare(strict_types=1);

namespace App\Auction\Domain\Event;

use App\Shared\Contract\Auction\AuctionEvents;
use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * A bid was taken. Everything a watcher needs to redraw the auction is in
 * here — new price, its place in the sequence, the end as it stands after
 * this bid — so that nobody has to ask for a snapshot to find out what a bid
 * did.
 *
 * The bidder's id is in here too, and it is an account id. That is fine for
 * an internal event and wrong for a browser: whatever forwards this outward
 * picks fields by name.
 */
final readonly class BidAccepted extends AbstractDomainEvent
{
    public function __construct(
        private string $auctionId,
        private string $bidId,
        private string $bidderId,
        private int $amountMinor,
        private string $currency,
        private int $sequence,
        private DateTimeImmutable $endsAt,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return AuctionEvents::BID_ACCEPTED;
    }

    public function aggregateId(): string
    {
        return $this->auctionId;
    }

    /**
     * @return array{auctionId: string, bidId: string, bidderId: string, amountMinor: int, currency: string, sequence: int, endsAt: string}
     */
    public function payload(): array
    {
        return [
            'auctionId' => $this->auctionId,
            'bidId' => $this->bidId,
            'bidderId' => $this->bidderId,
            'amountMinor' => $this->amountMinor,
            'currency' => $this->currency,
            'sequence' => $this->sequence,
            'endsAt' => $this->endsAt->format(DateTimeInterface::RFC3339_EXTENDED),
        ];
    }
}
