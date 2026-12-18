<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Event;

use App\Shared\Contract\Catalog\CatalogEvents;
use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class LotWithdrawn extends AbstractDomainEvent
{
    public function __construct(
        private string $lotId,
        private string $sellerId,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return CatalogEvents::LOT_WITHDRAWN;
    }

    public function aggregateId(): string
    {
        return $this->lotId;
    }

    /**
     * @return array{lotId: string, sellerId: string}
     */
    public function payload(): array
    {
        return ['lotId' => $this->lotId, 'sellerId' => $this->sellerId];
    }
}
