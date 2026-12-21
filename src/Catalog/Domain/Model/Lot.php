<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Catalog\Domain\Event\LotApproved;
use App\Catalog\Domain\Event\LotRejectedByCurator;
use App\Catalog\Domain\Event\LotSubmittedForReview;
use App\Catalog\Domain\Event\LotWithdrawn;
use App\Catalog\Domain\Exception\LotRejected;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Money\Money;
use DateTimeImmutable;

/**
 * One thing being sold, on its way from a seller's draft to something an
 * auction can schedule.
 *
 * Unlike Category, this records events: "a lot was approved" is the moment
 * another context starts caring, and Auction has no other way to learn it.
 *
 * Prices are kept as minor units and a currency code rather than as a single
 * opaque value. A Money stored in one column cannot answer "lots under five
 * hundred" in SQL, and a catalogue of an auction will be asked that. The
 * aggregate's own vocabulary is still Money: the two fields are storage, and
 * nothing outside this class sees them.
 */
final class Lot extends AggregateRoot
{
    private function __construct(
        private readonly LotId $id,
        private readonly SellerId $sellerId,
        private CategoryId $categoryId,
        private LotTitle $title,
        private LotDescription $description,
        private int $startingPriceMinor,
        private string $currency,
        private ?int $reservePriceMinor,
        private LotStatus $status,
        private readonly DateTimeImmutable $createdAt,
        private ?DateTimeImmutable $submittedAt,
        private ?DateTimeImmutable $decidedAt,
        private ?RejectionReason $rejectionReason,
    ) {}

    /**
     * @throws LotRejected
     */
    public static function draft(
        LotId $id,
        SellerId $sellerId,
        CategoryId $categoryId,
        LotTitle $title,
        LotDescription $description,
        Money $startingPrice,
        ?Money $reservePrice,
        DateTimeImmutable $at,
    ): self {
        self::assertPrices($startingPrice, $reservePrice);

        return new self(
            $id,
            $sellerId,
            $categoryId,
            $title,
            $description,
            $startingPrice->minorAmount(),
            $startingPrice->currency(),
            $reservePrice?->minorAmount(),
            LotStatus::Draft,
            $at,
            null,
            null,
            null,
        );
    }

    /**
     * Everything the seller can change, changed together.
     *
     * One method rather than six setters: a lot is reviewed as a whole, and a
     * catalogue where the title can move without the description having been
     * seen again is a catalogue whose approvals mean less than they look.
     *
     * @throws LotRejected
     */
    public function revise(
        CategoryId $categoryId,
        LotTitle $title,
        LotDescription $description,
        Money $startingPrice,
        ?Money $reservePrice,
    ): void {
        if (!$this->status->isEditable()) {
            throw LotRejected::cannotEdit($this->status);
        }

        self::assertPrices($startingPrice, $reservePrice);

        $this->categoryId = $categoryId;
        $this->title = $title;
        $this->description = $description;
        $this->startingPriceMinor = $startingPrice->minorAmount();
        $this->currency = $startingPrice->currency();
        $this->reservePriceMinor = $reservePrice?->minorAmount();
    }

    /**
     * @throws LotRejected
     */
    public function submitForReview(DateTimeImmutable $at): void
    {
        if (!$this->status->canBeSubmitted()) {
            throw LotRejected::cannotSubmit($this->status);
        }

        $this->status = LotStatus::UnderReview;
        $this->submittedAt = $at;

        // The previous rejection goes with the resubmission. Leaving it would
        // show a seller the reason their last attempt failed next to the
        // attempt that has not been looked at yet.
        $this->rejectionReason = null;
        $this->decidedAt = null;

        $this->recordThat(new LotSubmittedForReview($this->id->value, $this->sellerId->value, $at));
    }

    /**
     * @throws LotRejected
     */
    public function approve(DateTimeImmutable $at): void
    {
        $this->assertUnderReview();

        $this->status = LotStatus::Approved;
        $this->decidedAt = $at;

        $this->recordThat(new LotApproved(
            $this->id->value,
            $this->sellerId->value,
            $this->startingPriceMinor,
            $this->currency,
            $this->reservePriceMinor,
            $at,
        ));
    }

    /**
     * @throws LotRejected
     */
    public function reject(RejectionReason $reason, DateTimeImmutable $at): void
    {
        $this->assertUnderReview();

        $this->status = LotStatus::Rejected;
        $this->decidedAt = $at;
        $this->rejectionReason = $reason;

        $this->recordThat(new LotRejectedByCurator($this->id->value, $this->sellerId->value, $reason->value, $at));
    }

    /**
     * @throws LotRejected
     */
    public function withdraw(DateTimeImmutable $at): void
    {
        if (!$this->status->canBeWithdrawn()) {
            throw LotRejected::alreadyWithdrawn();
        }

        $this->status = LotStatus::Withdrawn;

        $this->recordThat(new LotWithdrawn($this->id->value, $this->sellerId->value, $at));
    }

    public function isOwnedBy(SellerId $sellerId): bool
    {
        return $this->sellerId->equals($sellerId);
    }

    public function id(): LotId
    {
        return $this->id;
    }

    public function sellerId(): SellerId
    {
        return $this->sellerId;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function title(): LotTitle
    {
        return $this->title;
    }

    public function description(): LotDescription
    {
        return $this->description;
    }

    public function startingPrice(): Money
    {
        return Money::ofMinor($this->startingPriceMinor, $this->currency);
    }

    public function reservePrice(): ?Money
    {
        return null === $this->reservePriceMinor
            ? null
            : Money::ofMinor($this->reservePriceMinor, $this->currency);
    }

    public function status(): LotStatus
    {
        return $this->status;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function submittedAt(): ?DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function decidedAt(): ?DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function rejectionReason(): ?RejectionReason
    {
        return $this->rejectionReason;
    }

    /**
     * @throws LotRejected
     */
    private static function assertPrices(Money $startingPrice, ?Money $reservePrice): void
    {
        if (!$startingPrice->isPositive()) {
            throw LotRejected::priceNotPositive();
        }

        if (!$reservePrice instanceof Money) {
            return;
        }

        if ($reservePrice->currency() !== $startingPrice->currency()) {
            // Money refuses to compare across currencies, so this would throw
            // from inside brick/money with a message about the library rather
            // than about the lot.
            throw LotRejected::reserveBelowStart();
        }

        if ($reservePrice->isLessThan($startingPrice)) {
            throw LotRejected::reserveBelowStart();
        }
    }

    /**
     * @throws LotRejected
     */
    private function assertUnderReview(): void
    {
        if (LotStatus::UnderReview !== $this->status) {
            throw LotRejected::notUnderReview($this->status);
        }
    }
}
