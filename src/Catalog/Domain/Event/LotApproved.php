<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Event;

use App\Shared\Contract\Catalog\CatalogEvents;
use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class LotApproved extends AbstractDomainEvent
{
    public function __construct(
        private string $lotId,
        private string $sellerId,
        private int $startingPriceMinor,
        private string $currency,
        private ?int $reservePriceMinor,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return CatalogEvents::LOT_APPROVED;
    }

    public function aggregateId(): string
    {
        return $this->lotId;
    }

    /**
     * The terms travel with the approval because they are what was approved.
     * Whoever sells this lot must sell it on these terms, and has no other
     * way to learn them: nobody outside this context may ask it anything.
     *
     * The reserve is in here, and the reserve is a secret from bidders. This
     * is an internal event. Anything that forwards events to a browser has
     * to pick fields by name, never pass a payload through.
     *
     * @return array{lotId: string, sellerId: string, startingPriceMinor: int, currency: string, reservePriceMinor: ?int}
     */
    public function payload(): array
    {
        return [
            'lotId' => $this->lotId,
            'sellerId' => $this->sellerId,
            'startingPriceMinor' => $this->startingPriceMinor,
            'currency' => $this->currency,
            'reservePriceMinor' => $this->reservePriceMinor,
        ];
    }
}
