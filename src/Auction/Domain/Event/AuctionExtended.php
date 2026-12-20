<?php

declare(strict_types=1);

namespace App\Auction\Domain\Event;

use App\Shared\Contract\Auction\AuctionEvents;
use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Soft-close moved the end. Carries both ends, so a client that missed the
 * bid which caused it can still tell its own clock what changed.
 */
final readonly class AuctionExtended extends AbstractDomainEvent
{
    public function __construct(
        private string $auctionId,
        private DateTimeImmutable $previousEndsAt,
        private DateTimeImmutable $endsAt,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return AuctionEvents::EXTENDED;
    }

    public function aggregateId(): string
    {
        return $this->auctionId;
    }

    /**
     * @return array{auctionId: string, previousEndsAt: string, endsAt: string}
     */
    public function payload(): array
    {
        return [
            'auctionId' => $this->auctionId,
            'previousEndsAt' => $this->previousEndsAt->format(DateTimeInterface::RFC3339_EXTENDED),
            'endsAt' => $this->endsAt->format(DateTimeInterface::RFC3339_EXTENDED),
        ];
    }
}
