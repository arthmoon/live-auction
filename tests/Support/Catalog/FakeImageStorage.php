<?php

declare(strict_types=1);

namespace App\Tests\Support\Catalog;

use App\Catalog\Application\Port\ImageStorage;
use App\Catalog\Application\Port\UploadTicket;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\ObjectKey;
use DateTimeImmutable;

/**
 * A stand-in that signs nothing. The real adapter's job is a signature, and a
 * double that pretended to produce one would be testing string formatting.
 * What the handler needs from the port is that a ticket comes back for the key
 * the aggregate chose.
 */
final class FakeImageStorage implements ImageStorage
{
    /** @var list<ObjectKey> */
    public array $presigned = [];

    public function presignUpload(ObjectKey $key, ImageType $type, int $maxBytes): UploadTicket
    {
        $this->presigned[] = $key;

        return new UploadTicket(
            'https://storage.test/' . $key->value . '?signature=fake',
            ['Content-Type' => $type->value],
            new DateTimeImmutable('2026-12-17T09:10:00+00:00'),
            $maxBytes,
        );
    }

    public function publicUrl(ObjectKey $key): string
    {
        return 'https://storage.test/' . $key->value;
    }
}
