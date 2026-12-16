<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\UserId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<UserId>
 */
final class UserIdType extends AbstractAggregateIdType
{
    public const string NAME = 'identity_user_id';

    protected function idClass(): string
    {
        return UserId::class;
    }
}
