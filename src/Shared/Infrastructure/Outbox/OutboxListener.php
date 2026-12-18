<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Outbox;

use App\Shared\Domain\Aggregate\AggregateRoot;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Drains what aggregates recorded into the flush that saves them.
 *
 * onFlush and not postFlush, and the difference is the whole point. onFlush
 * runs before Doctrine opens its transaction, so a row written to the
 * connection here would be committed on its own; and postFlush runs after the
 * commit, when it is too late to be part of anything. What does work is
 * handing Doctrine one more entity while it is still deciding what to write:
 * it then goes out in the same transaction as the aggregate, and a failure of
 * either is a failure of both.
 *
 * That is also why computeChangeSet() is called by hand. Change sets have
 * already been computed by the time this runs; an entity persisted now and not
 * computed is an entity Doctrine has been told about and will not write.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class OutboxListener
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $metadata = $em->getClassMetadata(OutboxMessage::class);

        // Insertions and updates, and deliberately nothing else. An aggregate
        // that recorded an event without changing a single column would not
        // be in either list — and an event that describes no change is not an
        // event, it is a mistake in the aggregate that recorded it.
        $written = [...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()];

        foreach ($written as $entity) {
            if (!$entity instanceof AggregateRoot) {
                continue;
            }

            foreach ($entity->releaseEvents() as $event) {
                $message = OutboxMessage::from($event);

                $em->persist($message);
                $uow->computeChangeSet($metadata, $message);
            }
        }
    }
}
