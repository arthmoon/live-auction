<?php

declare(strict_types=1);

namespace App\Identity\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class UserRegistered extends AbstractDomainEvent
{
    public function __construct(
        private string $userId,
        private string $email,
        private string $role,
        DateTimeImmutable $occurredAt,
        ?string $eventId = null,
    ) {
        parent::__construct($occurredAt, $eventId);
    }

    public static function eventName(): string
    {
        return 'identity.user_registered';
    }

    public function aggregateId(): string
    {
        return $this->userId;
    }

    /**
     * @return array{userId: string, email: string, role: string}
     */
    public function payload(): array
    {
        return [
            'userId' => $this->userId,
            'email' => $this->email,
            'role' => $this->role,
        ];
    }
}
