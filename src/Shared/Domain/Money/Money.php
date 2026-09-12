<?php

declare(strict_types=1);

namespace App\Shared\Domain\Money;

use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money as BrickMoney;
use Stringable;

/**
 * Money is an integer number of minor units plus a currency. Never a float.
 *
 * This wraps brick/money rather than exposing it, so that the domain depends on
 * our vocabulary and a library swap stays an infrastructure concern. Arithmetic
 * on mismatched currencies throws instead of silently producing a number.
 */
final readonly class Money implements Stringable
{
    private function __construct(private BrickMoney $amount)
    {
    }

    /**
     * @param int $minor amount in minor units (cents, kopeks)
     */
    public static function ofMinor(int $minor, string $currency): self
    {
        return new self(BrickMoney::ofMinor($minor, $currency));
    }

    /**
     * @param numeric-string $amount
     *
     * @throws MathException
     */
    public static function of(string $amount, string $currency): self
    {
        return new self(BrickMoney::of($amount, $currency));
    }

    public static function zero(string $currency): self
    {
        return new self(BrickMoney::zero($currency));
    }

    /**
     * @throws MoneyMismatchException
     */
    public function plus(self $other): self
    {
        return new self($this->amount->plus($other->amount));
    }

    /**
     * @throws MoneyMismatchException
     */
    public function minus(self $other): self
    {
        return new self($this->amount->minus($other->amount));
    }

    public function multipliedBy(int|string $factor): self
    {
        return new self($this->amount->multipliedBy($factor, RoundingMode::HALF_UP));
    }

    /**
     * @throws MoneyMismatchException
     */
    public function isGreaterThan(self $other): bool
    {
        return $this->amount->isGreaterThan($other->amount);
    }

    /**
     * @throws MoneyMismatchException
     */
    public function isGreaterThanOrEqualTo(self $other): bool
    {
        return $this->amount->isGreaterThanOrEqualTo($other->amount);
    }

    /**
     * @throws MoneyMismatchException
     */
    public function isLessThan(self $other): bool
    {
        return $this->amount->isLessThan($other->amount);
    }

    public function equals(self $other): bool
    {
        return $this->currency() === $other->currency()
            && $this->minorAmount() === $other->minorAmount();
    }

    public function isPositive(): bool
    {
        return $this->amount->isPositive();
    }

    public function isZero(): bool
    {
        return $this->amount->isZero();
    }

    public function minorAmount(): int
    {
        return $this->amount->getMinorAmount()->toInt();
    }

    public function currency(): string
    {
        return $this->amount->getCurrency()->getCurrencyCode();
    }

    public function __toString(): string
    {
        return (string) $this->amount;
    }
}
