<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

use App\Auction\Domain\Exception\AuctionRejected;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Stringable;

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
final readonly class SoftCloseRule implements Stringable
{
    /** Two integers and a colon, with room for numbers nobody will use. */
    public const int MAX_LENGTH = 21;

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
    /**
     * One column, not two.
     *
     * The pair is never queried — no report asks for auctions whose window is
     * longer than a minute — and two nullable columns would mean a half-set
     * state the code has to defend against on every read, with a branch no
     * test could ever reach. Written as one value, "no soft-close" is one
     * NULL and there is nothing to defend.
     */
    public function __toString(): string
    {
        return \sprintf('%d:%d', $this->windowSeconds, $this->extensionSeconds);
    }

    /**
     * A value object that validates on the way in has to validate on the way
     * out: a row edited by hand must not come back as an object whose
     * invariants never ran.
     *
     * A domain refusal here is not a domain decision, it is a corrupt row, so
     * it leaves as the argument error it actually is.
     *
     * @throws InvalidArgumentException
     */
    public static function fromString(string $value): self
    {
        // Named groups rather than offsets. $matches[0] is the whole match,
        // and "60:90" cast to int is 60 — so an offset off by one here would
        // read correctly for every possible input, which is to say the
        // numbers would not be saying anything.
        if (1 !== preg_match('/^(?<window>\d+):(?<extension>\d+)$/', $value, $matches)) {
            throw new InvalidArgumentException(\sprintf('"%s" is not a soft-close rule.', $value));
        }

        try {
            return self::of((int) $matches['window'], (int) $matches['extension']);
        } catch (AuctionRejected $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }
    }

    /**
     * The instant from which a bid starts earning time. Also the instant from
     * which an auction is "ending", which is the same question asked by the
     * interface rather than by a bid.
     */
    public function windowOpensAt(DateTimeImmutable $endsAt): DateTimeImmutable
    {
        return $endsAt->sub(new DateInterval(\sprintf('PT%dS', $this->windowSeconds)));
    }

    public function appliedTo(DateTimeImmutable $endsAt, DateTimeImmutable $bidAt): ?DateTimeImmutable
    {
        // Outside the window a bid earns nothing, however generous the
        // extension is. Without this the rule would read "a late bid adds
        // time" as "any bid adds time", which is only the same thing while
        // the extension is no longer than the window.
        if ($bidAt < $this->windowOpensAt($endsAt)) {
            return null;
        }

        $extended = $bidAt->add(new DateInterval(\sprintf('PT%dS', $this->extensionSeconds)));

        return $extended > $endsAt ? $extended : null;
    }
}
