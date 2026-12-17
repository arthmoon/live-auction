<?php

declare(strict_types=1);

namespace App\Identity\Domain\Event;

use App\Shared\Domain\Aggregate\AbstractDomainEvent;
use DateTimeImmutable;

/**
 * The credential itself changed — not its encoding.
 *
 * Carries no hash and no address: subscribers that need either can load the
 * user, and an event that carries a credential is an event that ends up in a
 * log, a queue and a backup.
 */
final readonly class PasswordChanged extends AbstractDomainEvent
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
        return 'identity.password_changed';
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
