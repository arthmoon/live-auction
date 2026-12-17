<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storage;

use App\Catalog\Application\Port\ImageStorage;
use App\Catalog\Application\Port\UploadTicket;
use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\ObjectKey;
use App\Catalog\Domain\Model\ProbedImage;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\S3\Input\DeleteObjectRequest;
use AsyncAws\S3\Input\GetObjectRequest;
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
 * The second client is the one that reads the object back: that one does need
 * to reach the store, so it is configured with the endpoint this container can
 * actually resolve.
 */
final readonly class S3ImageStorage implements ImageStorage
{
    public function __construct(
        private S3Client $publicClient,
        private S3Client $internalClient,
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

    public function probe(ObjectKey $key): ?ProbedImage
    {
        try {
            $object = $this->internalClient->getObject(new GetObjectRequest([
                'Bucket' => $this->bucket,
                'Key' => $key->value,
            ]));

            $bytes = $object->getBody()->getContentAsString();
        } catch (HttpException) {
            // Absent, or gone before we looked. Either way there is nothing to
            // judge, and the aggregate has a verdict for that.
            return null;
        }

        // getimagesizefromstring reads the header, not the pixels, so a file
        // that merely begins like a JPEG is caught here rather than by a
        // browser later. It returns false for anything it cannot parse —
        // which is the answer we want, as a type of null.
        $size = @getimagesizefromstring($bytes);

        if (false === $size) {
            return new ProbedImage(\strlen($bytes), null, 0, 0);
        }

        return new ProbedImage(
            \strlen($bytes),
            ImageType::tryFrom($size['mime']),
            $size[0],
            $size[1],
        );
    }

    public function delete(ObjectKey $key): void
    {
        $this->internalClient->deleteObject(new DeleteObjectRequest([
            'Bucket' => $this->bucket,
            'Key' => $key->value,
        ]));
    }

    public function publicUrl(ObjectKey $key): string
    {
        return \sprintf('%s/%s/%s', rtrim($this->publicEndpoint, '/'), $this->bucket, $key->value);
    }
}
