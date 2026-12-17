<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Model\ImageStatus;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Model\SellerId;
use App\Catalog\Domain\Repository\LotImageRepository;
use App\Catalog\Domain\Repository\LotRepository;
use App\Shared\Application\Port\CommandBus;

/**
 * The browser says the upload finished. Everything after that is our word
 * against the bucket's, so this only checks that the claim is one this seller
 * is entitled to make, and hands the file to a worker.
 */
final readonly class ConfirmImageUploadHandler
{
    public function __construct(
        private LotRepository $lots,
        private LotImageRepository $images,
        private CommandBus $commandBus,
    ) {}

    /**
     * @throws LotNotFound
     */
    public function __invoke(ConfirmImageUpload $command): void
    {
        $lotId = LotId::fromString($command->lotId);
        $lot = $this->lots->get($lotId);

        if (!$lot->isOwnedBy(SellerId::fromString($command->sellerId))) {
            throw LotNotFound::withId($lotId);
        }

        $image = $this->images->findById(LotImageId::fromString($command->imageId));

        // An image of another lot, or one already decided, is not a claim this
        // caller can make — and both answer the way a missing lot does rather
        // than confirming which of the two it was.
        if (!$image instanceof LotImage || !$image->lotId()->equals($lotId) || ImageStatus::Awaited !== $image->status()) {
            throw LotNotFound::withId($lotId);
        }

        $this->commandBus->dispatch(new ValidateLotImage($image->id()->value));
    }
}
