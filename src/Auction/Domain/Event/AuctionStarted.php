<?php

declare(strict_types=1);

namespace App\Auction\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class AuctionStarted extends AbstractDomainEvent
{
    public function __construct(
        private string $auctionId,
        private string $lotId,
        private DateTimeImmutable $endsAt,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'auction.started';
    }

    public function aggregateId(): string
    {
        return $this->auctionId;
    }

    /**
     * endsAt travels with the event because a client that has just been told
     * bidding is open needs to draw a countdown, and asking for it in a
     * second round trip is a second chance to be told something older.
     *
     * @return array{auctionId: string, lotId: string, endsAt: string}
     */
    public function payload(): array
    {
        return [
            'auctionId' => $this->auctionId,
            'lotId' => $this->lotId,
            'endsAt' => $this->endsAt->format(DateTimeInterface::RFC3339_EXTENDED),
        ];
    }
}
