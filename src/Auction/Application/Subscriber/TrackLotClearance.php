<?php

declare(strict_types=1);

namespace App\Auction\Application\Subscriber;

use App\Auction\Domain\Model\LotClearance;
use App\Auction\Domain\Model\LotId;
use App\Auction\Domain\Model\SaleTerms;
use App\Auction\Domain\Repository\LotClearanceRepository;
use App\Shared\Contract\Catalog\CatalogEvents;
use App\Shared\Contract\IntegrationEvent;
use UnexpectedValueException;

/**
 * Listens to Catalog so that Auction never has to ask it anything.
 *
 * Every integration event passes through here and almost all of them are
 * somebody else's; those are let go without comment. The two that matter are
 * matched by name, the way a subscriber in another service would have to.
 *
 * An event with the right name and a payload that cannot be read is another
 * matter. That is the publisher breaking its contract, and it is thrown so
 * that the transport retries it and then parks it where someone will see —
 * swallowing it would turn a broken contract into a lot that mysteriously
 * can never be scheduled.
 */
final readonly class TrackLotClearance
{
    public function __construct(private LotClearanceRepository $clearances) {}

    public function __invoke(IntegrationEvent $event): void
    {
        $cleared = match ($event->name) {
            CatalogEvents::LOT_APPROVED => true,
            CatalogEvents::LOT_WITHDRAWN => false,
            default => null,
        };

        if (null === $cleared) {
            return;
        }

        $lotId = $event->payload['lotId'] ?? null;

        if (!\is_string($lotId)) {
            throw new UnexpectedValueException(\sprintf('%s arrived without a lotId.', $event->name));
        }

        $id = LotId::fromString($lotId);
        $clearance = $this->clearances->forLot($id);

        if ($cleared) {
            // Read before anything is written. Terms that cannot be read are
            // the same broken contract as a missing lot id, and are thrown
            // the same way.
            $terms = SaleTerms::fromArray($event->payload);

            if ($clearance instanceof LotClearance) {
                $clearance->grant($terms, $event->occurredAt);
            } else {
                $clearance = LotClearance::granted($id, $terms, $event->occurredAt);
            }
        } elseif ($clearance instanceof LotClearance) {
            $clearance->revoke($event->occurredAt);
        } else {
            $clearance = LotClearance::revoked($id, $event->occurredAt);
        }

        $this->clearances->save($clearance);
    }
}
