<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storage;

use App\Catalog\Application\Port\ImageStorage;
use App\Catalog\Application\Port\UploadTicket;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\ObjectKey;
use AsyncAws\S3\Input\PutObjectRequest;
use AsyncAws\S3\S3Client;
use DateInterval;
use Psr\Clock\ClockInterface;

/**
 * MinIO locally, provider storage in production. The application only ever
 * speaks S3, so the difference is a DSN.
 *
 * The client here is configured with the *public* endpoint — the host a
 * browser can reach — and that is deliberate. A SigV4 signature covers the
 * Host header, so a URL signed against the compose service name and then
 * rewritten to localhost is a URL the store rejects with 403. Signing needs no
 * network, so it can be done against a host this container never talks to.
 *
 * The validator that reads the object back is the one that needs the internal
 * endpoint, and it gets its own client.
 */
final readonly class S3ImageStorage implements ImageStorage
{
    public function __construct(
        private S3Client $publicClient,
        private ClockInterface $clock,
        private string $bucket,
        private string $publicEndpoint,
        private string $uploadTtl,
    ) {}

    public function presignUpload(ObjectKey $key, ImageType $type, int $maxBytes): UploadTicket
    {
        $expiresAt = $this->clock->now()->add(new DateInterval($this->uploadTtl));

        $request = new PutObjectRequest([
            'Bucket' => $this->bucket,
            'Key' => $key->value,
            // Signed in, so the store itself refuses a PUT that arrives
            // claiming something else. The check happens where the bytes land
            // rather than where we hope they land.
            'ContentType' => $type->value,
        ]);

        return new UploadTicket(
            $this->publicClient->presign($request, $expiresAt),
            ['Content-Type' => $type->value],
            $expiresAt,
            $maxBytes,
        );
    }

    public function publicUrl(ObjectKey $key): string
    {
        return \sprintf('%s/%s/%s', rtrim($this->publicEndpoint, '/'), $this->bucket, $key->value);
    }
}
