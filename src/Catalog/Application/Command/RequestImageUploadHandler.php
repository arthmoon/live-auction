<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\ImageStorage;
use App\Catalog\Domain\Exception\ImageRefused;
use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotImageRepository;
use App\Catalog\Domain\Repository\LotRepository;
use Psr\Clock\ClockInterface;

final readonly class RequestImageUploadHandler
{
    public function __construct(
        private LotRepository $lots,
        private LotImageRepository $images,
        private ImageStorage $storage,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws LotNotFound
     * @throws LotRejected
     * @throws ImageRefused
     */
    public function __invoke(RequestImageUpload $command): ImageUpload
    {
        $lotId = LotId::fromString($command->lotId);
        $lot = $this->lots->get($lotId);

        if (!$lot->isOwnedBy(SellerId::fromString($command->sellerId))) {
            throw LotNotFound::withId($lotId);
        }

        // Photographs are part of what a curator looked at, so they move only
        // while the lot does.
        if (!$lot->status()->isEditable()) {
            throw LotRejected::cannotEdit($lot->status());
        }

        $taken = $this->images->countFor($lotId);

        if ($taken >= LotImage::PER_LOT) {
            throw ImageRefused::tooMany(LotImage::PER_LOT);
        }

        $type = ImageType::fromContentType($command->contentType);

        $image = LotImage::requested(
            LotImageId::generate(),
            $lotId,
            $type,
            $taken,
            $this->clock->now(),
        );

        // Saved before the link is handed out, not after. The other order
        // leaves a signed permission in the world with nothing recording that
        // we gave it.
        $this->images->save($image);

        return new ImageUpload(
            $image->id()->value,
            $this->storage->presignUpload($image->objectKey(), $type, LotImage::MAX_BYTES),
        );
    }
}
