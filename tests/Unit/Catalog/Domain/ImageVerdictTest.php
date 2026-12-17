<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Exception\ImageRefused;
use App\Catalog\Domain\Model\ImageRefusal;
use App\Catalog\Domain\Model\ImageStatus;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Model\ProbedImage;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the bucket holds, judged.
 *
 * The facts come from infrastructure because reading an image header needs a
 * library; the decision lives here, which is what lets every case be written
 * down without a file on disk.
 */
#[CoversClass(LotImage::class)]
#[CoversClass(ImageRefusal::class)]
final class ImageVerdictTest extends TestCase
{
    private const string AT = '2026-12-17T09:05:00+00:00';

    public function testAPhotographIsAccepted(): void
    {
        $image = $this->awaited();

        $image->check(new ProbedImage(500_000, ImageType::Jpeg, 1600, 1200), new DateTimeImmutable(self::AT));

        self::assertSame(ImageStatus::Ready, $image->status());
        self::assertTrue($image->isVisible());
        self::assertNull($image->refusal());
        self::assertSame(self::AT, $image->settledAt()?->format(DATE_RFC3339));
    }

    #[DataProvider('refusals')]
    public function testWhatIsNotAPhotographOfThisLot(?ProbedImage $probed, ImageRefusal $expected): void
    {
        $image = $this->awaited();

        $image->check($probed, new DateTimeImmutable(self::AT));

        self::assertSame(ImageStatus::Refused, $image->status());
        self::assertFalse($image->isVisible());
        self::assertSame($expected, $image->refusal());
    }

    /**
     * @return iterable<string, array{?ProbedImage, ImageRefusal}>
     */
    public static function refusals(): iterable
    {
        yield 'nothing was uploaded' => [null, ImageRefusal::Missing];

        yield 'too large' => [
            new ProbedImage(LotImage::MAX_BYTES + 1, ImageType::Jpeg, 1600, 1200),
            ImageRefusal::TooLarge,
        ];

        yield 'not an image at all' => [
            new ProbedImage(1000, null, 0, 0),
            ImageRefusal::NotAnImage,
        ];

        // The store enforced the Content-Type header. Nothing until the worker
        // opens the file knows whether that header was true.
        yield 'a png calling itself a jpeg' => [
            new ProbedImage(500_000, ImageType::Png, 1600, 1200),
            ImageRefusal::TypeMismatch,
        ];

        yield 'too narrow' => [
            new ProbedImage(500_000, ImageType::Jpeg, LotImage::MIN_SIDE - 1, 1200),
            ImageRefusal::TooSmall,
        ];

        yield 'too short' => [
            new ProbedImage(500_000, ImageType::Jpeg, 1600, LotImage::MIN_SIDE - 1),
            ImageRefusal::TooSmall,
        ];
    }

    public function testExactlyTheSmallestAcceptableImageIsAccepted(): void
    {
        $image = $this->awaited();

        $image->check(
            new ProbedImage(500_000, ImageType::Jpeg, LotImage::MIN_SIDE, LotImage::MIN_SIDE),
            new DateTimeImmutable(self::AT),
        );

        self::assertSame(ImageStatus::Ready, $image->status());
    }

    public function testExactlyTheLargestAcceptableFileIsAccepted(): void
    {
        $image = $this->awaited();

        $image->check(
            new ProbedImage(LotImage::MAX_BYTES, ImageType::Jpeg, 1600, 1200),
            new DateTimeImmutable(self::AT),
        );

        self::assertSame(ImageStatus::Ready, $image->status());
    }

    /**
     * Size is checked before the type, so a file too large to accept is never
     * handed to a decoder.
     */
    public function testAnOversizedFileIsRefusedWithoutBeingDecoded(): void
    {
        $image = $this->awaited();

        $image->check(new ProbedImage(LotImage::MAX_BYTES + 1, null, 0, 0), new DateTimeImmutable(self::AT));

        self::assertSame(ImageRefusal::TooLarge, $image->refusal());
    }

    /**
     * Delivery is at-least-once, so the message arrives again sooner or later.
     */
    public function testASecondVerdictIsRefused(): void
    {
        $image = $this->awaited();
        $image->check(new ProbedImage(1000, null, 0, 0), new DateTimeImmutable(self::AT));

        $this->expectException(ImageRefused::class);
        $this->expectExceptionMessage('already been checked');

        $image->check(new ProbedImage(500_000, ImageType::Jpeg, 1600, 1200), new DateTimeImmutable(self::AT));
    }

    public function testEveryRefusalCanBeExplainedToTheSeller(): void
    {
        foreach (ImageRefusal::cases() as $refusal) {
            self::assertNotSame('', $refusal->explain());
        }
    }

    private function awaited(): LotImage
    {
        return LotImage::requested(
            LotImageId::generate(),
            LotId::generate(),
            ImageType::Jpeg,
            0,
            new DateTimeImmutable('2026-12-17T09:00:00+00:00'),
        );
    }
}
