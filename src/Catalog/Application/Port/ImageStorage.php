<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\ObjectKey;
use App\Catalog\Domain\Model\ProbedImage;

/**
 * The object store, as the application needs it.
 *
 * Media does not pass through PHP. The browser writes to the store directly
 * and reads from it directly; this port exists so that the application can
 * hand out permission and, later, check what arrived.
 */
interface ImageStorage
{
    public function presignUpload(ObjectKey $key, ImageType $type, int $maxBytes): UploadTicket;

    /**
     * What is actually in the bucket under this key, or null if nothing is.
     *
     * Reads the object: the size alone would not catch a file that is the
     * right length and not an image, and that is the whole reason this runs
     * at all.
     */
    public function probe(ObjectKey $key): ?ProbedImage;

    /**
     * Used when a photograph is refused. The row stays as the record of why;
     * the bytes do not, because keeping a file we have decided not to show is
     * paying to store someone else's problem.
     */
    public function delete(ObjectKey $key): void;

    /**
     * Where a browser reads the object. Not the endpoint the application uses:
     * inside a compose network the store answers to a name that means nothing
     * outside it.
     */
    public function publicUrl(ObjectKey $key): string;
}
