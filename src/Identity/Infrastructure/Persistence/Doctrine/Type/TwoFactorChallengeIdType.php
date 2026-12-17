<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\TwoFactorChallengeId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<TwoFactorChallengeId>
 */
final class TwoFactorChallengeIdType extends AbstractAggregateIdType
{
    public const string NAME = 'identity_two_factor_challenge_id';

    protected function idClass(): string
    {
        return TwoFactorChallengeId::class;
    }
}
