<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Type;

use App\Catalog\Domain\Model\RejectionReason;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<RejectionReason>
 */
final class RejectionReasonType extends AbstractStringValueType
{
    public const string NAME = 'catalog_rejection_reason';

    protected function valueClass(): string
    {
        return RejectionReason::class;
    }

    protected function fromString(string $value): RejectionReason
    {
        return RejectionReason::fromString($value);
    }

    protected function maxLength(): int
    {
        return RejectionReason::MAX_LENGTH;
    }

    protected function isText(): bool
    {
        return true;
    }
}
