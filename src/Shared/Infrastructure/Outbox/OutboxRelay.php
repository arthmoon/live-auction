<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Outbox;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SortDirection;
use Throwable;

/**
 * Moves what the outbox holds to wherever it is going, oldest first.
 *
 * FOR UPDATE, and pointedly not SKIP LOCKED. Skipping locked rows is the usual
 * advice for a queue with several consumers, and it is right when order does
 * not matter: two relays would each take a different slice and whichever
 * committed first would publish first. Here order is the product. With a
 * plain lock a second relay waits for the first, re-reads, and finds those
 * rows already published — slower, and correct.
 *
 * What is guaranteed is the order of each aggregate's own events, as long as
 * writes to that aggregate are serialised (for an auction they are: every bid
 * locks the row). It is not a global order. Sequence numbers are handed out
 * at insert and transactions commit when they like, so a later number can
 * become visible before an earlier one; reading by "not yet published"
 * rather than by "greater than the last one seen" is what keeps the earlier
 * row from being skipped for good.
 */
final readonly class OutboxRelay
{
    public function __construct(
        private EntityManagerInterface $em,
        private OutboxPublisher $publisher,
        private ClockInterface $clock,
    ) {}

    /**
     * One pass. Returns how many events went out, so a caller can tell an
     * empty outbox from a busy one.
     *
     * All or nothing: if the publisher refuses the fifth event, the first
     * four are rolled back with it and the whole batch is offered again.
     * Half a batch marked as published would be a batch whose order depends
     * on where it failed.
     *
     * @param positive-int $batchSize
     */
    public function relay(int $batchSize = 100): int
    {
        $connection = $this->em->getConnection();
        $messages = [];

        $connection->beginTransaction();

        try {
            /** @var list<OutboxMessage> $messages */
            $messages = $this->em->createQueryBuilder()
                ->select('m')
                ->from(OutboxMessage::class, 'm')
                ->where('m.publishedAt IS NULL')
                ->orderBy('m.seq', SortDirection::Ascending)
                ->setMaxResults($batchSize)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getResult();

            $now = $this->clock->now();

            foreach ($messages as $message) {
                $this->publisher->publish($message);
                $message->markPublished($now);
            }

            $this->em->flush();
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        } finally {
            // In both outcomes. After a commit this keeps a long-running
            // relay from holding every event it has ever published. After a
            // rollback it matters more: these objects say "published" and
            // their rows do not, and the next flush of anything at all would
            // write that lie down.
            foreach ($messages as $message) {
                $this->em->detach($message);
            }
        }

        return \count($messages);
    }
}
