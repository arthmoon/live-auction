<?php

declare(strict_types=1);

namespace App\Identity\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

/**
 * Worth announcing on its own: someone got in without the phone that is
 * supposed to be the second factor. The owner should hear about it, and
 * "remaining" is how they learn they are running out.
 */
final readonly class RecoveryCodeUsed extends AbstractDomainEvent
{
    public function __construct(
        private string $userId,
        private int $remaining,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'identity.recovery_code_used';
    }

    public function aggregateId(): string
    {
        return $this->userId;
    }

    /**
     * @return array{userId: string, remaining: int}
     */
    public function payload(): array
    {
        return ['userId' => $this->userId, 'remaining' => $this->remaining];
    }
}
