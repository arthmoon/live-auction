<?php

declare(strict_types=1);

namespace App\Shared\Contract\Catalog;

/**
 * The names Catalog publishes under, for whoever listens.
 *
 * One definition, read from both sides: Catalog's event classes return these
 * and subscribers match on them. A name typed twice is a name that will one
 * day be typed two ways, and the subscriber on the wrong side of the typo
 * fails by hearing nothing — which looks exactly like nothing happening.
 *
 * Only what somebody actually subscribes to is listed. A constant here is a
 * promise that the name will not change.
 */
final class CatalogEvents
{
    /**
     * Payload: lotId, sellerId, startingPriceMinor, currency,
     * reservePriceMinor (null when the lot has no reserve).
     */
    public const string LOT_APPROVED = 'catalog.lot_approved';

    /** Payload: lotId, sellerId. */
    public const string LOT_WITHDRAWN = 'catalog.lot_withdrawn';
}
