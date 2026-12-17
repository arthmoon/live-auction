<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\PasswordResetId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<PasswordResetId>
 */
final class PasswordResetIdType extends AbstractAggregateIdType
{
    public const string NAME = 'identity_password_reset_id';

    protected function idClass(): string
    {
        return PasswordResetId::class;
    }
}
