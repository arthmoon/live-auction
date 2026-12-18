<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Persistence\Doctrine\Type;

use App\Auction\Domain\Model\SoftCloseRule;
use App\Shared\Infrastructure\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<SoftCloseRule>
 */
final class SoftCloseRuleType extends AbstractStringValueType
{
    public const string NAME = 'auction_soft_close';

    protected function valueClass(): string
    {
        return SoftCloseRule::class;
    }

    protected function fromString(string $value): SoftCloseRule
    {
        return SoftCloseRule::fromString($value);
    }

    protected function maxLength(): int
    {
        return SoftCloseRule::MAX_LENGTH;
    }
}
