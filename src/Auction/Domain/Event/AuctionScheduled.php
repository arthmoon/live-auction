<?php

declare(strict_types=1);

namespace App\Auction\Domain\Event;

use App\Shared\Contract\Auction\AuctionEvents;
use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class AuctionScheduled extends AbstractDomainEvent
{
    public function __construct(
        private string $auctionId,
        private string $lotId,
        private int $startingPriceMinor,
        private int $bidIncrementMinor,
        private string $currency,
        private DateTimeImmutable $startsAt,
        private DateTimeImmutable $endsAt,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return AuctionEvents::SCHEDULED;
    }

    public function aggregateId(): string
    {
        return $this->auctionId;
    }

    /**
     * Where bidding starts and by how much it moves: what anyone needs to
     * know to take part. The reserve is not here and must never be — this
     * event is announced, and a reserve that is announced is not a reserve.
     *
     * @return array{auctionId: string, lotId: string, startingPriceMinor: int, bidIncrementMinor: int, currency: string, startsAt: string, endsAt: string}
     */
    public function payload(): array
    {
        return [
            'auctionId' => $this->auctionId,
            'lotId' => $this->lotId,
            'startingPriceMinor' => $this->startingPriceMinor,
            'bidIncrementMinor' => $this->bidIncrementMinor,
            'currency' => $this->currency,
            'startsAt' => $this->startsAt->format(DateTimeInterface::RFC3339_EXTENDED),
            'endsAt' => $this->endsAt->format(DateTimeInterface::RFC3339_EXTENDED),
        ];
    }
}
