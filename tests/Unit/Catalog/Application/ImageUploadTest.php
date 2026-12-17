<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\ConfirmImageUpload;
use App\Catalog\Application\Command\ConfirmImageUploadHandler;
use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\CreateCategoryHandler;
use App\Catalog\Application\Command\DraftLot;
use App\Catalog\Application\Command\DraftLotHandler;
use App\Catalog\Application\Command\ImageUpload;
use App\Catalog\Application\Command\RequestImageUpload;
use App\Catalog\Application\Command\RequestImageUploadHandler;
use App\Catalog\Application\Command\SubmitLotForReview;
use App\Catalog\Application\Command\SubmitLotForReviewHandler;
use App\Catalog\Application\Command\ValidateLotImage;
use App\Catalog\Application\Command\ValidateLotImageHandler;
use App\Catalog\Domain\Exception\ImageRefused;
use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\ImageRefusal;
use App\Catalog\Domain\Model\ImageStatus;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Model\ObjectKey;
use App\Catalog\Domain\Model\ProbedImage;
use App\Catalog\Domain\Model\SellerId;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Catalog\CollectingBus;
use App\Tests\Support\Catalog\FakeImageStorage;
use App\Tests\Support\Catalog\InMemoryCategoryRepository;
use App\Tests\Support\Catalog\InMemoryLotImageRepository;
use App\Tests\Support\Catalog\InMemoryLotRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestImageUploadHandler::class)]
#[CoversClass(ConfirmImageUploadHandler::class)]
#[CoversClass(ValidateLotImageHandler::class)]
#[CoversClass(RequestImageUpload::class)]
#[CoversClass(ConfirmImageUpload::class)]
#[CoversClass(ValidateLotImage::class)]
#[CoversClass(ImageUpload::class)]
final class ImageUploadTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private InMemoryLotRepository $lots;

    private InMemoryLotImageRepository $images;

    private FakeImageStorage $storage;

    private RequestImageUploadHandler $request;

    private SubmitLotForReviewHandler $submit;

    private ConfirmImageUploadHandler $confirm;

    private ValidateLotImageHandler $validate;

    private CollectingBus $bus;

    private string $sellerId;

    private LotId $lotId;

    protected function setUp(): void
    {
        $this->lots = new InMemoryLotRepository();
        $this->images = new InMemoryLotImageRepository();
        $this->storage = new FakeImageStorage();
        $categories = new InMemoryCategoryRepository();
        $clock = new FrozenClock(self::NOW);

        $this->bus = new CollectingBus();

        $this->request = new RequestImageUploadHandler($this->lots, $this->images, $this->storage, $clock);
        $this->submit = new SubmitLotForReviewHandler($this->lots, $clock);
        $this->confirm = new ConfirmImageUploadHandler($this->lots, $this->images, $this->bus);
        $this->validate = new ValidateLotImageHandler($this->images, $this->storage, $clock);

        $this->sellerId = SellerId::generate()->value;
        $categoryId = (new CreateCategoryHandler($categories, $this->lots))(new CreateCategory('Watches'))->value;

        $this->lotId = (new DraftLotHandler($this->lots, $categories, $clock))(new DraftLot(
            $this->sellerId,
            $categoryId,
            'A perfectly good title',
            'Long enough to be a description.',
            50000,
            'EUR',
        ));
    }

    public function testAskingForAnUploadRecordsItBeforeHandingOverTheLink(): void
    {
        $upload = ($this->request)($this->aRequest());

        $image = $this->images->findById(LotImageId::fromString($upload->imageId));

        self::assertNotNull($image, 'The row has to exist before the file does.');
        self::assertFalse($image->isVisible());
        self::assertStringContainsString($image->objectKey()->value, $upload->ticket->url);
    }

    /**
     * The ticket states the type the browser is expected to send, so the
     * object carries the right metadata and the extension matches. It is not
     * a guarantee: the store accepts a PUT that declares something else, and
     * catching that is the validator's job.
     */
    public function testTheTicketPinsTheContentType(): void
    {
        $upload = ($this->request)($this->aRequest('image/png'));

        self::assertSame(['Content-Type' => 'image/png'], $upload->ticket->headers);
        self::assertSame(LotImage::MAX_BYTES, $upload->ticket->maxBytes);
        self::assertCount(1, $this->storage->presigned);
        self::assertStringEndsWith('.png', $this->storage->presigned[0]->value);
    }

    public function testImagesAreNumberedInTheOrderTheyWereAskedFor(): void
    {
        ($this->request)($this->aRequest());
        ($this->request)($this->aRequest());

        $positions = array_map(
            static fn(LotImage $image): int => $image->position(),
            $this->images->findForLot($this->lotId),
        );

        self::assertSame([0, 1], $positions);
    }

    /**
     * A link handed out is a slot taken. Otherwise asking for twelve and
     * uploading nothing would let the thirteenth through.
     */
    public function testALotCarriesOnlySoMany(): void
    {
        for ($i = 0; $i < LotImage::PER_LOT; ++$i) {
            ($this->request)($this->aRequest());
        }

        $this->expectException(ImageRefused::class);
        $this->expectExceptionMessage('at most 12 images');

        ($this->request)($this->aRequest());
    }

    public function testAFormatWeDoNotShowIsRefused(): void
    {
        $this->expectException(ImageRefused::class);

        ($this->request)($this->aRequest('image/svg+xml'));
    }

    /**
     * Photographs are part of what a curator looked at, so they move only
     * while the lot does.
     */
    public function testNoNewImagesWhileALotIsUnderReview(): void
    {
        ($this->submit)(new SubmitLotForReview($this->lotId->value, $this->sellerId));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('under_review can no longer be edited');

        ($this->request)($this->aRequest());
    }

    public function testAnotherSellersLotIsSimplyNotThere(): void
    {
        $this->expectException(LotNotFound::class);

        ($this->request)(new RequestImageUpload($this->lotId->value, SellerId::generate()->value, 'image/jpeg'));
    }

    public function testConfirmingHandsTheFileToAWorker(): void
    {
        $upload = ($this->request)($this->aRequest());

        ($this->confirm)(new ConfirmImageUpload($this->lotId->value, $upload->imageId, $this->sellerId));

        self::assertCount(1, $this->bus->dispatched);
        self::assertInstanceOf(ValidateLotImage::class, $this->bus->dispatched[0]);
        self::assertSame($upload->imageId, $this->bus->dispatched[0]->imageId);
    }

    public function testAnImageOfAnotherLotCannotBeConfirmed(): void
    {
        $upload = ($this->request)($this->aRequest());

        $this->expectException(LotNotFound::class);

        ($this->confirm)(new ConfirmImageUpload($this->lotId->value, $upload->imageId, SellerId::generate()->value));
    }

    public function testConfirmingSomethingAlreadyDecidedIsRefused(): void
    {
        $upload = ($this->request)($this->aRequest());
        $this->uploadFor($upload->imageId, new ProbedImage(500_000, ImageType::Jpeg, 1600, 1200));
        ($this->validate)(new ValidateLotImage($upload->imageId));

        $this->expectException(LotNotFound::class);

        ($this->confirm)(new ConfirmImageUpload($this->lotId->value, $upload->imageId, $this->sellerId));
    }

    public function testAGoodPhotographBecomesVisibleAndStays(): void
    {
        $upload = ($this->request)($this->aRequest());
        $key = $this->uploadFor($upload->imageId, new ProbedImage(500_000, ImageType::Jpeg, 1600, 1200));

        ($this->validate)(new ValidateLotImage($upload->imageId));

        $image = $this->images->findById(LotImageId::fromString($upload->imageId));
        self::assertNotNull($image);
        self::assertTrue($image->isVisible());
        self::assertTrue($this->storage->has($key), 'An accepted photograph stays in the bucket.');
    }

    /**
     * The row survives as the record of why; the bytes do not, because keeping
     * a file we have decided not to show is paying to store someone else's
     * problem.
     */
    public function testARefusedPhotographIsDeletedFromTheBucket(): void
    {
        $upload = ($this->request)($this->aRequest());
        $key = $this->uploadFor($upload->imageId, new ProbedImage(1000, null, 0, 0));

        ($this->validate)(new ValidateLotImage($upload->imageId));

        $image = $this->images->findById(LotImageId::fromString($upload->imageId));
        self::assertNotNull($image);
        self::assertSame(ImageRefusal::NotAnImage, $image->refusal());
        self::assertFalse($this->storage->has($key));
    }

    public function testNothingUploadedIsRefusedToo(): void
    {
        $upload = ($this->request)($this->aRequest());

        ($this->validate)(new ValidateLotImage($upload->imageId));

        $image = $this->images->findById(LotImageId::fromString($upload->imageId));
        self::assertNotNull($image);
        self::assertSame(ImageRefusal::Missing, $image->refusal());
    }

    /**
     * Delivery is at-least-once, so this message arrives again sooner or
     * later. A retry must not be able to turn a refusal into an acceptance.
     */
    public function testAReplayedMessageChangesNothing(): void
    {
        $upload = ($this->request)($this->aRequest());
        $key = $this->uploadFor($upload->imageId, new ProbedImage(1000, null, 0, 0));

        ($this->validate)(new ValidateLotImage($upload->imageId));

        // The bytes are gone, so a second pass would find nothing and would
        // refuse it again — which is only harmless because it never runs.
        $this->storage->put($key, new ProbedImage(500_000, ImageType::Jpeg, 1600, 1200));
        ($this->validate)(new ValidateLotImage($upload->imageId));

        $image = $this->images->findById(LotImageId::fromString($upload->imageId));
        self::assertNotNull($image);
        self::assertSame(ImageStatus::Refused, $image->status());
        self::assertSame(ImageRefusal::NotAnImage, $image->refusal());
    }

    public function testAMessageForSomethingThatIsNotThereIsIgnored(): void
    {
        ($this->validate)(new ValidateLotImage(LotImageId::generate()->value));

        self::assertSame([], $this->storage->deleted);
    }

    /**
     * A refused image frees its slot, because the object is gone and the row
     * only survives as the record of why.
     */
    public function testARefusedImageDoesNotHoldASlot(): void
    {
        $upload = ($this->request)($this->aRequest());
        $this->uploadFor($upload->imageId, new ProbedImage(1000, null, 0, 0));
        ($this->validate)(new ValidateLotImage($upload->imageId));

        self::assertSame(0, $this->images->countFor($this->lotId));
    }

    private function uploadFor(string $imageId, ProbedImage $probed): ObjectKey
    {
        $image = $this->images->findById(LotImageId::fromString($imageId));
        self::assertNotNull($image);

        $this->storage->put($image->objectKey(), $probed);

        return $image->objectKey();
    }

    private function aRequest(string $contentType = 'image/jpeg'): RequestImageUpload
    {
        return new RequestImageUpload($this->lotId->value, $this->sellerId, $contentType);
    }
}
