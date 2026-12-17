<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

enum ImageStatus: string
{
    /**
     * A link has been handed out and nothing has been checked.
     *
     * The row exists before the file does, which is the whole point: an upload
     * that goes straight to the object store leaves the application with no
     * other way to know that it was ever asked for.
     */
    case Awaited = 'awaited';

    /** Checked and shown. */
    case Ready = 'ready';

    /** Checked and refused. The object is deleted; the row stays as the record of why. */
    case Refused = 'refused';

    public function isVisible(): bool
    {
        return self::Ready === $this;
    }
}
