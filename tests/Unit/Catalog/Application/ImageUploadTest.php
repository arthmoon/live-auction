<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\CreateCategoryHandler;
use App\Catalog\Application\Command\DraftLot;
use App\Catalog\Application\Command\DraftLotHandler;
use App\Catalog\Application\Command\ImageUpload;
use App\Catalog\Application\Command\RequestImageUpload;
use App\Catalog\Application\Command\RequestImageUploadHandler;
use App\Catalog\Application\Command\SubmitLotForReview;
use App\Catalog\Application\Command\SubmitLotForReviewHandler;
use App\Catalog\Domain\Exception\ImageRefused;
use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Model\SellerId;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Catalog\FakeImageStorage;
use App\Tests\Support\Catalog\InMemoryCategoryRepository;
use App\Tests\Support\Catalog\InMemoryLotImageRepository;
use App\Tests\Support\Catalog\InMemoryLotRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestImageUploadHandler::class)]
#[CoversClass(RequestImageUpload::class)]
#[CoversClass(ImageUpload::class)]
final class ImageUploadTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private InMemoryLotRepository $lots;

    private InMemoryLotImageRepository $images;

    private FakeImageStorage $storage;

    private RequestImageUploadHandler $request;

    private SubmitLotForReviewHandler $submit;

    private string $sellerId;

    private LotId $lotId;

    protected function setUp(): void
    {
        $this->lots = new InMemoryLotRepository();
        $this->images = new InMemoryLotImageRepository();
        $this->storage = new FakeImageStorage();
        $categories = new InMemoryCategoryRepository();
        $clock = new FrozenClock(self::NOW);

        $this->request = new RequestImageUploadHandler($this->lots, $this->images, $this->storage, $clock);
        $this->submit = new SubmitLotForReviewHandler($this->lots, $clock);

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
     * The signature covers the content type, so the store itself refuses a PUT
     * that arrives claiming something else.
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

    private function aRequest(string $contentType = 'image/jpeg'): RequestImageUpload
    {
        return new RequestImageUpload($this->lotId->value, $this->sellerId, $contentType);
    }
}
