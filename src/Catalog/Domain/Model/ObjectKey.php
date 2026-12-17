<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use InvalidArgumentException;
use Stringable;

/**
 * Where the file lives in the bucket.
 *
 * Built from ids rather than from anything a person typed. A key derived from
 * a filename invites every traversal and encoding trick there is, and buys
 * nothing: nobody reads these paths, and the original name belongs in a
 * Content-Disposition header if it is ever wanted at all.
 */
final readonly class ObjectKey implements Stringable
{
    private function __construct(public string $value) {}

    public static function forLotImage(LotId $lotId, LotImageId $imageId, string $extension): self
    {
        // Two levels rather than one flat prefix: object stores shard by key
        // prefix, and a million keys under "lots/" is a hot partition waiting
        // to be discovered under load.
        return new self(\sprintf('lots/%s/%s.%s', $lotId->value, $imageId->value, $extension));
    }

    public static function fromString(string $value): self
    {
        if (1 !== preg_match('#^[a-z0-9]+(/[a-zA-Z0-9._-]+)+$#', $value)) {
            throw new InvalidArgumentException('An object key must be a plain path of safe characters.');
        }

        if (str_contains($value, '..')) {
            throw new InvalidArgumentException('An object key must not contain a path traversal.');
        }

        return new self($value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
