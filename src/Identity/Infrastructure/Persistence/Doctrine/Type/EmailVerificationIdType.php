<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\EmailVerificationId;
use App\Shared\Infrastructure\Doctrine\Type\AbstractAggregateIdType;

/**
 * @extends AbstractAggregateIdType<EmailVerificationId>
 */
final class EmailVerificationIdType extends AbstractAggregateIdType
{
    public const string NAME = 'identity_email_verification_id';

    protected function idClass(): string
    {
        return EmailVerificationId::class;
    }
}
