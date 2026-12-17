<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Auction\Domain\Exception\AuctionRejected;
use DateInterval;
use DateTimeImmutable;

/**
 * The answer to sniping.
 *
 * Without it the winning move is to bid in the last second, which is a
 * contest of network latency rather than of how much anyone wants the lot.
 * A bid inside the window pushes the end out, so there is always time to
 * answer it.
 *
 * There is no "disabled" rule. A sale that ends when it says it ends simply
 * has none, and the aggregate holds null — a rule whose numbers are zero
 * would be an object whose own fields mean nothing, and nothing could tell
 * one such object from another.
 */
final readonly class SoftCloseRule
{
    private function __construct(
        public int $windowSeconds,
        public int $extensionSeconds,
    ) {}

    /**
     * @throws AuctionRejected
     */
    public static function of(int $windowSeconds, int $extensionSeconds): self
    {
        if ($windowSeconds < 1 || $extensionSeconds < 1) {
            throw AuctionRejected::softCloseNotPositive();
        }

        return new self($windowSeconds, $extensionSeconds);
    }

    /**
     * The new end this bid earns, or null when it earns none.
     *
     * Measured from the bid, not from the old end, so ten bids in the last
     * second give ten seconds rather than ten extensions. And never earlier
     * than the end we already have: an extension that shortened an auction
     * would be a way to end one early by bidding in it.
     */
    public function appliedTo(DateTimeImmutable $endsAt, DateTimeImmutable $bidAt): ?DateTimeImmutable
    {
        // Outside the window a bid earns nothing, however generous the
        // extension is. Without this the rule would read "a late bid adds
        // time" as "any bid adds time", which is only the same thing while
        // the extension is no longer than the window.
        if ($bidAt < $endsAt->sub(new DateInterval(\sprintf('PT%dS', $this->windowSeconds)))) {
            return null;
        }

        $extended = $bidAt->add(new DateInterval(\sprintf('PT%dS', $this->extensionSeconds)));

        return $extended > $endsAt ? $extended : null;
    }
}
