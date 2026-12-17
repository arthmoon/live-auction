<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Exception\ImageRefused;
use App\Catalog\Domain\Model\ImageStatus;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotImage;
use App\Catalog\Domain\Model\LotImageId;
use App\Catalog\Domain\Model\ObjectKey;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(LotImage::class)]
#[CoversClass(ImageStatus::class)]
#[CoversClass(ImageType::class)]
#[CoversClass(ObjectKey::class)]
#[CoversClass(ImageRefused::class)]
final class LotImageTest extends TestCase
{
    private const string AT = '2026-12-17T09:00:00+00:00';

    private const string LATER = '2026-12-17T09:05:00+00:00';

    /**
     * The row exists before the file does. Without it there is no way to tell
     * a file we asked for from one somebody pushed into the bucket.
     */
    public function testARequestedImageIsNotYetAnImage(): void
    {
        $image = $this->requested();

        self::assertSame(ImageStatus::Awaited, $image->status());
        self::assertFalse($image->isVisible());
        self::assertNull($image->settledAt());
    }

    public function testTheKeyIsBuiltFromIdsAndTheFormatsExtension(): void
    {
        $lotId = LotId::generate();
        $imageId = LotImageId::generate();

        $image = LotImage::requested($imageId, $lotId, ImageType::WebP, 0, new DateTimeImmutable(self::AT));

        self::assertSame(
            \sprintf('lots/%s/%s.webp', $lotId->value, $imageId->value),
            $image->objectKey()->value,
        );
    }

    public function testBeingCheckedMakesItVisible(): void
    {
        $image = $this->requested();

        $image->markReady(new DateTimeImmutable(self::LATER));

        self::assertSame(ImageStatus::Ready, $image->status());
        self::assertTrue($image->isVisible());
        self::assertSame(self::LATER, $image->settledAt()?->format(DATE_RFC3339));
    }

    public function testBeingRefusedDoesNot(): void
    {
        $image = $this->requested();

        $image->refuse(new DateTimeImmutable(self::LATER));

        self::assertSame(ImageStatus::Refused, $image->status());
        self::assertFalse($image->isVisible());
        self::assertSame(self::LATER, $image->settledAt()?->format(DATE_RFC3339));
    }

    /**
     * Otherwise "refused" is a state an image can leave by being validated
     * again, which is what a replayed message would do.
     */
    public function testADecisionIsMadeOnce(): void
    {
        $image = $this->requested();
        $image->refuse(new DateTimeImmutable(self::AT));

        $this->expectException(ImageRefused::class);
        $this->expectExceptionMessage('already been checked');

        $image->markReady(new DateTimeImmutable(self::LATER));
    }

    public function testAnAcceptedImageIsNotRefusedLater(): void
    {
        $image = $this->requested();
        $image->markReady(new DateTimeImmutable(self::AT));

        $this->expectException(ImageRefused::class);

        $image->refuse(new DateTimeImmutable(self::LATER));
    }

    public function testItRemembersWhereItBelongsAndInWhatOrder(): void
    {
        $lotId = LotId::generate();

        $image = LotImage::requested(LotImageId::generate(), $lotId, ImageType::Jpeg, 3, new DateTimeImmutable(self::AT));

        self::assertTrue($image->lotId()->equals($lotId));
        self::assertSame(3, $image->position());
        self::assertSame(ImageType::Jpeg, $image->type());
        self::assertSame(self::AT, $image->requestedAt()->format(DATE_RFC3339));
    }

    #[DataProvider('contentTypes')]
    public function testWhatABrowserSaysIsMappedToAFormat(string $contentType, ImageType $expected): void
    {
        self::assertSame($expected, ImageType::fromContentType($contentType));
    }

    /**
     * @return iterable<string, array{string, ImageType}>
     */
    public static function contentTypes(): iterable
    {
        yield 'jpeg' => ['image/jpeg', ImageType::Jpeg];
        yield 'png' => ['image/png', ImageType::Png];
        yield 'webp' => ['image/webp', ImageType::WebP];
        yield 'upper case' => ['IMAGE/JPEG', ImageType::Jpeg];
        yield 'with parameters' => ['image/jpeg; charset=binary', ImageType::Jpeg];
        yield 'padded' => ['  image/png  ', ImageType::Png];
    }

    #[DataProvider('notImages')]
    public function testWhatIsNotAFormatALotIsPhotographedIn(string $contentType): void
    {
        $this->expectException(ImageRefused::class);
        $this->expectExceptionMessage('is not a format a lot may be photographed in');

        ImageType::fromContentType($contentType);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notImages(): iterable
    {
        yield 'empty' => [''];
        yield 'a document' => ['application/pdf'];
        // Vector images carry script. A catalogue that renders them inline is
        // a catalogue that renders whatever a seller wrote.
        yield 'svg' => ['image/svg+xml'];
        yield 'a tiff nobody can display' => ['image/tiff'];
        yield 'a lie' => ['image/jpeg/../../etc/passwd'];
    }

    public function testEachFormatHasItsOwnExtension(): void
    {
        self::assertSame('jpg', ImageType::Jpeg->extension());
        self::assertSame('png', ImageType::Png->extension());
        self::assertSame('webp', ImageType::WebP->extension());
    }

    /**
     * Keys are built from ids, never from anything a person typed — a key made
     * from a filename invites every traversal trick there is and buys nothing,
     * because nobody reads these paths.
     */
    #[DataProvider('notKeys')]
    public function testWhatIsNotAnObjectKey(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        ObjectKey::fromString($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'no prefix' => ['file.jpg'];
        yield 'absolute' => ['/lots/a/b.jpg'];
        yield 'traversal' => ['lots/../../etc/passwd'];
        yield 'a space' => ['lots/a/b c.jpg'];
        yield 'a query string' => ['lots/a/b.jpg?x=1'];
    }

    public function testAKeyReadBackFromStorageIsAccepted(): void
    {
        $key = $this->requested()->objectKey();

        self::assertSame($key->value, ObjectKey::fromString($key->value)->value);
        self::assertSame($key->value, (string) $key);
    }

    private function requested(): LotImage
    {
        return LotImage::requested(
            LotImageId::generate(),
            LotId::generate(),
            ImageType::Jpeg,
            0,
            new DateTimeImmutable(self::AT),
        );
    }
}
