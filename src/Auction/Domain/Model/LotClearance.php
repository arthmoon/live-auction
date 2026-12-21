<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use DateTimeImmutable;

/**
 * What this context knows about whether a lot may be put up for sale.
 *
 * Auction cannot ask Catalog — it may not even import it. It listens instead,
 * and this is what it remembers of what it heard: the curator approved the
 * lot, or the lot has since been withdrawn.
 *
 * Events arrive at least once and, across a real broker, not always in the
 * order they happened. So each record carries the moment of the last thing it
 * heard and ignores anything that is not newer. Without that, a redelivered
 * "approved" arriving after "withdrawn" would quietly put a withdrawn lot
 * back on sale.
 *
 * Which is also why a withdrawal is kept rather than deleted. A deleted row
 * remembers nothing, and the stale approval would find no one to contradict
 * it.
 */
final class LotClearance
{
    private function __construct(
        private readonly LotId $lotId,
        private bool $cleared,
        private ?SaleTerms $terms,
        private DateTimeImmutable $asOf,
    ) {}

    public static function granted(LotId $lotId, SaleTerms $terms, DateTimeImmutable $at): self
    {
        return new self($lotId, true, $terms, $at);
    }

    /**
     * A withdrawal for a lot we never heard approved. Still worth writing
     * down: the approval may simply be late, and when it turns up it must
     * find something newer than itself already here.
     */
    public static function revoked(LotId $lotId, DateTimeImmutable $at): self
    {
        return new self($lotId, false, null, $at);
    }

    /**
     * An approval always brings the terms it approved. A lot approved a
     * second time, after being withdrawn and revised, is sold on the new
     * ones.
     */
    public function grant(SaleTerms $terms, DateTimeImmutable $at): void
    {
        if (!$this->isNews($at)) {
            return;
        }

        $this->cleared = true;
        $this->terms = $terms;
        $this->asOf = $at;
    }

    /**
     * The terms are kept. They are no longer an offer, but they are still
     * the last thing that was approved, and nothing is gained by forgetting.
     */
    public function revoke(DateTimeImmutable $at): void
    {
        if (!$this->isNews($at)) {
            return;
        }

        $this->cleared = false;
        $this->asOf = $at;
    }

    public function allowsSale(): bool
    {
        return $this->cleared;
    }

    /**
     * The terms a lot may be sold on right now, or null if it may not be
     * sold. One question rather than two, so that nobody can ask "is it
     * cleared?" and then read terms that have since stopped applying.
     */
    public function saleTerms(): ?SaleTerms
    {
        return $this->cleared ? $this->terms : null;
    }

    public function lotId(): LotId
    {
        return $this->lotId;
    }

    public function asOf(): DateTimeImmutable
    {
        return $this->asOf;
    }

    /**
     * Not newer means not heard. That covers the same event delivered twice,
     * and it settles a tie in favour of what was heard first — arbitrary, but
     * the same answer every time, which a tie needs more than it needs to be
     * right.
     */
    private function isNews(DateTimeImmutable $at): bool
    {
        return $at > $this->asOf;
    }
}
