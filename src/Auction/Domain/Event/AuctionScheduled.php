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
     * @return array{auctionId: string, lotId: string, startsAt: string, endsAt: string}
     */
    public function payload(): array
    {
        return [
            'auctionId' => $this->auctionId,
            'lotId' => $this->lotId,
            'startsAt' => $this->startsAt->format(DateTimeInterface::RFC3339_EXTENDED),
            'endsAt' => $this->endsAt->format(DateTimeInterface::RFC3339_EXTENDED),
        ];
    }
}
