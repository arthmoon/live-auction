<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Bidding;

use App\Auction\Application\Port\BidSerialization;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Model\Auction;
use App\Auction\Domain\Model\AuctionId;
use App\Auction\Infrastructure\Persistence\Doctrine\Type\AuctionIdType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Strategy B of the plan, and the first: SELECT ... FOR UPDATE on the
 * auction's row, inside a transaction that ends when the bid is written.
 *
 * The obvious one, and correct in an obvious way: a second bid on the same
 * auction waits for the first to commit, then reads the price the first one
 * set. The cost is equally obvious — a connection held for the whole bid, and
 * a queue on one row when an auction is busy — and measuring that cost
 * against the alternatives is the point of having more than one.
 *
 * The bid is decided on the row as it is once locked, never on a copy the
 * process already held. An auction left in the identity map — a long-lived
 * worker, a second bid in one process — would otherwise be locked in the
 * database and read from memory, and the bid decided on a price that is no
 * longer the price. So a copy already loaded is let go before the read.
 *
 * Not the refresh hint, which is the usual answer and was the first one
 * here: refreshing writes the row back into the existing object, and Auction
 * has readonly properties, which Doctrine will not overwrite with a fresh
 * instance of the same id. The hint turned exactly the case it was there
 * for into an exception.
 *
 * Letting go also drops anything done to that copy outside the lock, which
 * is right: a change to an auction made without holding it is not a change
 * this is willing to write.
 */
final readonly class PessimisticRowLock implements BidSerialization
{
    public function __construct(private EntityManagerInterface $em) {}

    /**
     * The transaction is opened and closed here by hand, not with the entity
     * manager's wrapInTransaction(). That one closes the entity manager on
     * any exception at all — including a refused bid, which is an ordinary
     * answer — and a closed entity manager stays closed for the rest of the
     * process. A rollback and a cleared unit of work are what a failure here
     * actually calls for.
     */
    public function serialize(AuctionId $id, callable $work): mixed
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $result = $this->decide($id, $work);
            $this->em->flush();
            $connection->commit();

            return $result;
        } catch (Throwable $e) {
            $connection->rollBack();

            // Whatever the work changed or handed over to be written is in
            // the unit of work and must not be written by somebody else's
            // flush later.
            $this->em->clear();

            throw $e;
        }
    }

    /**
     * @template T
     *
     * @param callable(Auction): T $work
     *
     * @return T
     */
    private function decide(AuctionId $id, callable $work): mixed
    {
        $this->forgetLoadedCopyOf($id);

        $auction = $this->em->createQueryBuilder()
            ->select('a')
            ->from(Auction::class, 'a')
            ->where('a.id = :id')
            ->setParameter('id', $id, AuctionIdType::NAME)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        if (!$auction instanceof Auction) {
            throw AuctionNotFound::withId($id);
        }

        $result = $work($auction);

        // Persisted, so that the auction is part of the flush however it
        // was obtained.
        $this->em->persist($auction);

        return $result;
    }

    /**
     * Through the identity map rather than by computing Doctrine's key for
     * it: there are rarely more than one or two auctions loaded, and walking
     * them does not depend on how a custom id type is hashed.
     */
    private function forgetLoadedCopyOf(AuctionId $id): void
    {
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[Auction::class] ?? [] as $loaded) {
            if ($loaded instanceof Auction && $loaded->id()->equals($id)) {
                $this->em->detach($loaded);
            }
        }
    }
}
