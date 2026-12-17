<?php

declare(strict_types=1);

namespace App\Identity\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class TwoFactorDisabled extends AbstractDomainEvent
{
    public function __construct(
        private string $userId,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'identity.two_factor_disabled';
    }

    public function aggregateId(): string
    {
        return $this->userId;
    }

    /**
     * @return array{userId: string}
     */
    public function payload(): array
    {
        return ['userId' => $this->userId];
    }
}
