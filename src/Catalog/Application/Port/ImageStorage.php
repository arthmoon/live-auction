<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Model\ImageType;
use App\Catalog\Domain\Model\ObjectKey;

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
     * Where a browser reads the object. Not the endpoint the application uses:
     * inside a compose network the store answers to a name that means nothing
     * outside it.
     */
    public function publicUrl(ObjectKey $key): string;
}
