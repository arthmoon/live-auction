<?php

declare(strict_types=1);

namespace App\Identity\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class EmailVerified extends AbstractDomainEvent
{
    public function __construct(
        private string $userId,
        private string $email,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'identity.email_verified';
    }

    public function aggregateId(): string
    {
        return $this->userId;
    }

    /**
     * @return array{userId: string, email: string}
     */
    public function payload(): array
    {
        return ['userId' => $this->userId, 'email' => $this->email];
    }
}
