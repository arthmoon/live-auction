<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\ImageStorage;
use App\Catalog\Domain\Model\ImageStatus;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Repository\LotImageRepository;
use Psr\Clock\ClockInterface;

final readonly class ValidateLotImageHandler
{
    public function __construct(
        private LotImageRepository $images,
        private ImageStorage $storage,
        private ClockInterface $clock,
    ) {}

    public function __invoke(ValidateLotImage $command): void
    {
        $image = $this->images->findById(LotImageId::fromString($command->imageId));

        // Delivery is at-least-once, so this runs again sooner or later. An
        // image that has already been decided is left exactly as it was: a
        // retry must not be able to turn a refusal into an acceptance.
        if (!$image instanceof LotImage || ImageStatus::Awaited !== $image->status()) {
            return;
        }

        $image->check($this->storage->probe($image->objectKey()), $this->clock->now());

        $this->images->save($image);

        if (!$image->isVisible()) {
            // After the decision is stored, not before. The other order can
            // delete the bytes and then fail to write the verdict, leaving a
            // row that still says "awaited" over an object that is gone.
            $this->storage->delete($image->objectKey());
        }
    }
}
