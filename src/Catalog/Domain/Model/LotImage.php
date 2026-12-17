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

    /**
     * Six hundred pixels on the short side. Below that a bidder cannot see the
     * thing they are being asked to pay for, and a catalogue of thumbnails is
     * a catalogue nobody trusts.
     */
    public const int MIN_SIDE = 600;

    private function __construct(
        private readonly LotImageId $id,
        private readonly LotId $lotId,
        private readonly ObjectKey $objectKey,
        private readonly ImageType $type,
        private ImageStatus $status,
        private readonly int $position,
        private readonly DateTimeImmutable $requestedAt,
        private ?DateTimeImmutable $settledAt,
        private ?ImageRefusal $refusal,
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
            null,
        );
    }

    /**
     * Decides on what the bucket actually holds.
     *
     * Infrastructure brings the facts — reading an image header needs a
     * library — and the decision is made here, because what counts as an
     * acceptable photograph is a rule about the catalogue, not about GD.
     *
     * Null means nothing was uploaded before anyone looked.
     *
     * @throws ImageRefused
     */
    public function check(?ProbedImage $probed, DateTimeImmutable $at): void
    {
        $refusal = $this->verdict($probed);

        $refusal instanceof ImageRefusal
            ? $this->refuse($refusal, $at)
            : $this->settle(ImageStatus::Ready, $at);
    }

    /**
     * @throws ImageRefused
     */
    private function refuse(ImageRefusal $refusal, DateTimeImmutable $at): void
    {
        $this->settle(ImageStatus::Refused, $at);

        $this->refusal = $refusal;
    }

    public function refusal(): ?ImageRefusal
    {
        return $this->refusal;
    }

    private function verdict(?ProbedImage $probed): ?ImageRefusal
    {
        if (!$probed instanceof ProbedImage) {
            return ImageRefusal::Missing;
        }

        // Size before decoding: a file too large to accept is refused without
        // asking a decoder to parse it, which is also the one check that costs
        // nothing to run first.
        if ($probed->bytes > self::MAX_BYTES) {
            return ImageRefusal::TooLarge;
        }

        if (!$probed->type instanceof ImageType) {
            return ImageRefusal::NotAnImage;
        }

        // What the upload claimed, against what the bytes are. The claim was
        // made in the presigned request and the store does not verify it, so
        // this line is the only place the two are ever compared.
        if ($probed->type !== $this->type) {
            return ImageRefusal::TypeMismatch;
        }

        if ($probed->width < self::MIN_SIDE || $probed->height < self::MIN_SIDE) {
            return ImageRefusal::TooSmall;
        }

        return null;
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
