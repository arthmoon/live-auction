<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Catalog\Domain\Exception\ImageRefused;
use DateTimeImmutable;

/**
 * One photograph of a lot, and the record that we agreed to receive it.
 *
 * The row exists before the file does. An upload that goes straight to the
 * object store never passes through the application, so without a row written
 * when the link is handed out there is no way to tell a file we asked for from
 * a file somebody pushed into the bucket.
 */
final class LotImage
{
    /**
     * Enough to show an object from every side and in detail; few enough that
     * a page stays a page. A lot needing more than this is two lots.
     */
    public const int PER_LOT = 12;

    /** Ten mebibytes. A photograph, not a scan of a painting. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    private function __construct(
        private readonly LotImageId $id,
        private readonly LotId $lotId,
        private readonly ObjectKey $objectKey,
        private readonly ImageType $type,
        private ImageStatus $status,
        private readonly int $position,
        private readonly DateTimeImmutable $requestedAt,
        private ?DateTimeImmutable $settledAt,
    ) {}

    public static function requested(
        LotImageId $id,
        LotId $lotId,
        ImageType $type,
        int $position,
        DateTimeImmutable $at,
    ): self {
        return new self(
            $id,
            $lotId,
            ObjectKey::forLotImage($lotId, $id, $type->extension()),
            $type,
            ImageStatus::Awaited,
            $position,
            $at,
            null,
        );
    }

    /**
     * @throws ImageRefused
     */
    public function markReady(DateTimeImmutable $at): void
    {
        $this->settle(ImageStatus::Ready, $at);
    }

    /**
     * @throws ImageRefused
     */
    public function refuse(DateTimeImmutable $at): void
    {
        $this->settle(ImageStatus::Refused, $at);
    }

    public function isVisible(): bool
    {
        return $this->status->isVisible();
    }

    public function id(): LotImageId
    {
        return $this->id;
    }

    public function lotId(): LotId
    {
        return $this->lotId;
    }

    public function objectKey(): ObjectKey
    {
        return $this->objectKey;
    }

    public function type(): ImageType
    {
        return $this->type;
    }

    public function status(): ImageStatus
    {
        return $this->status;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function requestedAt(): DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function settledAt(): ?DateTimeImmutable
    {
        return $this->settledAt;
    }

    /**
     * A decision is made once. Checking twice is cheap; a second check that
     * silently overwrote the first would make "refused" a state an image could
     * leave by being validated again.
     *
     * @throws ImageRefused
     */
    private function settle(ImageStatus $status, DateTimeImmutable $at): void
    {
        if (ImageStatus::Awaited !== $this->status) {
            throw ImageRefused::alreadySettled();
        }

        $this->status = $status;
        $this->settledAt = $at;
    }
}
