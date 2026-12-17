<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\TwoFactorId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<TwoFactorId>
 */
final class TwoFactorIdType extends AbstractAggregateIdType
{
    public const string NAME = 'identity_two_factor_id';

    protected function idClass(): string
    {
        return TwoFactorId::class;
    }
}
