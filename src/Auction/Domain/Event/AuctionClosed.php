<?php

declare(strict_types=1);

namespace App\Auction\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

/**
 * Bidding is over. Who won, and whether the reserve was met, is not here:
 * that is decided from the bids, by the context that holds them.
 */
final readonly class AuctionClosed extends AbstractDomainEvent
{
    public function __construct(
        private string $auctionId,
        private string $lotId,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'auction.closed';
    }

    public function aggregateId(): string
    {
        return $this->auctionId;
    }

    /**
     * @return array{auctionId: string, lotId: string}
     */
    public function payload(): array
    {
        return ['auctionId' => $this->auctionId, 'lotId' => $this->lotId];
    }
}
