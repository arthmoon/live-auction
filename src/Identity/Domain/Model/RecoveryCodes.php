<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use DateTimeImmutable;

/**
 * The set handed over when the second factor is switched on: hashes only, each
 * either unused or carrying the moment it was spent.
 *
 * Spent codes are kept rather than deleted. "Seven left" is a number the person
 * should see, and a code that was used at a time nobody remembers is the first
 * thing anyone asks about after an account is taken over.
 */
final readonly class RecoveryCodes
{
    public const int COUNT = 10;

    /**
     * @param array<string, ?string> $codes hash => the moment it was spent, in
     *                                      RFC 3339, or null while unused
     */
    private function __construct(private array $codes) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param list<RecoveryCode> $codes
     */
    public static function issue(array $codes): self
    {
        $hashes = [];
        foreach ($codes as $code) {
            $hashes[$code->hash()->value] = null;
        }

        return new self($hashes);
    }

    /**
     * @param array<string, ?string> $codes
     */
    public static function fromArray(array $codes): self
    {
        return new self($codes);
    }

    /**
     * @return array<string, ?string>
     */
    public function toArray(): array
    {
        return $this->codes;
    }

    public function hasUnused(TokenHash $hash): bool
    {
        return array_any($this->codes, fn(?string $usedAt, $stored): bool => null === $usedAt && hash_equals($stored, $hash->value));
    }

    public function consume(TokenHash $hash, DateTimeImmutable $at): self
    {
        foreach ($this->codes as $stored => $usedAt) {
            if (null === $usedAt && hash_equals($stored, $hash->value)) {
                $codes = $this->codes;
                $codes[$stored] = $at->format(DATE_RFC3339);

                return new self($codes);
            }
        }

        // Nothing matched, so nothing changes. Returning a copy would be a new
        // object that is equal to this one, which is a difference no test can
        // see and every reader has to think about.
        return $this;
    }

    public function remaining(): int
    {
        return \count(array_filter($this->codes, static fn(?string $usedAt): bool => null === $usedAt));
    }

    public function total(): int
    {
        return \count($this->codes);
    }
}
