<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

/**
 * Carries the reason, because the one subscriber this will have is the one
 * that tells the seller — and making it load the lot to find out why would be
 * a query against the write model on the way to an email.
 */
final readonly class LotRejectedByCurator extends AbstractDomainEvent
{
    public function __construct(
        private string $lotId,
        private string $sellerId,
        private string $reason,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'catalog.lot_rejected';
    }

    public function aggregateId(): string
    {
        return $this->lotId;
    }

    /**
     * @return array{lotId: string, sellerId: string, reason: string}
     */
    public function payload(): array
    {
        return ['lotId' => $this->lotId, 'sellerId' => $this->sellerId, 'reason' => $this->reason];
    }
}
