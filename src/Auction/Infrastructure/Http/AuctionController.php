<?php

declare(strict_types=1);

namespace App\Auction\Infrastructure\Http;

use App\Auction\Application\Command\BidReceipt;
use App\Auction\Application\Command\PlaceBid;
use App\Auction\Application\Command\ScheduleAuction;
use App\Auction\Application\Query\AuctionSnapshot;
use App\Auction\Application\Query\GetAuctionSnapshot;
use App\Auction\Domain\Exception\AuctionNotFound;
use App\Auction\Domain\Exception\AuctionRejected;
use App\Auction\Domain\Exception\BidRejected;
use App\Auction\Domain\Model\AuctionId;
use App\Shared\Contract\Identity\AuthenticatedUser;
use App\Shared\Infrastructure\Http\Idempotency\IdempotentRequests;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Putting a lot on the calendar is the house's decision; watching the clock
 * is anybody's.
 *
 * The same split as the catalogue: security.yaml opens GET for the context,
 * and the role that may write sits on the route.
 */
#[AsController]
final readonly class AuctionController
{
    /**
     * A moment with its offset written out, and nothing else. PHP's own
     * parser would also accept "tomorrow" and "next friday", and would read a
     * time without an offset in whatever zone the server happens to be in —
     * which is how an auction ends an hour early for everyone on the other
     * side of a clock change.
     */
    private const string MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    public function __construct(
        private MessageBusInterface $commandBus,
        #[Target('query.bus')]
        private MessageBusInterface $queryBus,
        private IdempotentRequests $idempotency,
    ) {}

    #[Route('/api/auctions', name: 'auction_schedule', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function schedule(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->toArray();

        try {
            $softClose = $payload['softClose'] ?? null;

            $envelope = $this->commandBus->dispatch(new ScheduleAuction(
                \is_string($payload['lotId'] ?? null) ? $payload['lotId'] : '',
                $this->moment($payload, 'startsAt'),
                $this->moment($payload, 'endsAt'),
                $this->wholeNumber($payload, 'bidIncrementMinor'),
                \is_array($softClose) ? $this->seconds($softClose, 'windowSeconds') : null,
                \is_array($softClose) ? $this->seconds($softClose, 'extensionSeconds') : null,
            ));
        } catch (HandlerFailedException $e) {
            // A lot id that is not an id is the caller's mistake in what they
            // sent, not a missing thing: 422 here, where the same exception
            // on the way to reading an auction means 404.
            return $e->getPrevious() instanceof InvalidArgumentException
                ? $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'Invalid input', $e->getPrevious()->getMessage())
                : $this->translate($e);
        } catch (InvalidArgumentException $e) {
            return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'Invalid input', $e->getMessage());
        }

        $id = $envelope->last(HandledStamp::class)?->getResult();

        if (!$id instanceof AuctionId) {
            throw new LogicException('ScheduleAuction must be handled by exactly one handler returning an AuctionId.');
        }

        return new JsonResponse(['id' => $id->value], Response::HTTP_CREATED);
    }

    #[Route('/api/auctions/{id}', name: 'auction_snapshot', methods: ['GET'])]
    public function snapshot(string $id): JsonResponse
    {
        try {
            $envelope = $this->queryBus->dispatch(new GetAuctionSnapshot($id));
        } catch (HandlerFailedException $e) {
            // An id that is not an id names nothing, and is answered like
            // any other auction that is not there.
            return $e->getPrevious() instanceof InvalidArgumentException
                ? $this->problem(Response::HTTP_NOT_FOUND, 'No such auction', 'No auction with that id.')
                : $this->translate($e);
        }

        $snapshot = $envelope->last(HandledStamp::class)?->getResult();

        if (!$snapshot instanceof AuctionSnapshot) {
            throw new LogicException('GetAuctionSnapshot must be handled by exactly one handler returning an AuctionSnapshot.');
        }

        return new JsonResponse([
            'id' => $snapshot->id,
            'lotId' => $snapshot->lotId,
            'status' => $snapshot->status,
            'startingPriceMinor' => $snapshot->startingPriceMinor,
            'bidIncrementMinor' => $snapshot->bidIncrementMinor,
            'currency' => $snapshot->currency,
            'currentPriceMinor' => $snapshot->currentPriceMinor,
            'bidCount' => $snapshot->bidCount,
            'minimumBidMinor' => $snapshot->minimumBidMinor,
            'startsAt' => $this->format($snapshot->startsAt),
            'endsAt' => $this->format($snapshot->endsAt),
            'takingBids' => $snapshot->takingBids,
            'ending' => $snapshot->ending,
            'softClose' => null === $snapshot->softCloseWindowSeconds ? null : [
                'windowSeconds' => $snapshot->softCloseWindowSeconds,
                'extensionSeconds' => $snapshot->softCloseExtensionSeconds,
            ],
            'serverTime' => $this->format($snapshot->serverTime),
        ]);
    }

    /**
     * A bid, from an account whose address is proved: ROLE_BIDDER is held
     * back from any other (see Identity's SecurityUser).
     *
     * Synchronous on purpose. The bidder is waiting for the answer, and the
     * answer — taken or not, at what price, until when — is the whole point;
     * a bid queued and decided later would be a bid whose bidder learns the
     * outcome from somebody else.
     */
    #[Route('/api/auctions/{id}/bids', name: 'auction_place_bid', methods: ['POST'])]
    #[IsGranted('ROLE_BIDDER')]
    public function bid(string $id, #[CurrentUser] AuthenticatedUser $user, Request $request): JsonResponse
    {
        // A bid has to be safe to send twice: one that timed out on the way
        // back was either taken or not, and the bidder cannot tell which.
        // The fingerprint is the request as sent — the same key with a
        // different auction or amount is a different request.
        return $this->idempotency->handle(
            $user->id(),
            $request->headers->get(IdempotentRequests::HEADER),
            $request->getMethod() . ' ' . $request->getPathInfo() . "\n" . $request->getContent(),
            fn(): JsonResponse => $this->placeBid($id, $user, $request),
        );
    }

    private function placeBid(string $id, AuthenticatedUser $user, Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->toArray();

        try {
            $envelope = $this->commandBus->dispatch(new PlaceBid(
                $id,
                $user->id(),
                $this->wholeNumber($payload, 'amountMinor'),
            ));
        } catch (InvalidArgumentException $e) {
            return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'Invalid input', $e->getMessage());
        } catch (HandlerFailedException $e) {
            $cause = $e->getPrevious() ?? $e;

            return match (true) {
                // A refused bid is an ordinary answer, not a fault, and 409
                // says what it is: the request was fine, the state of the
                // auction is what said no.
                $cause instanceof BidRejected => $this->problem(Response::HTTP_CONFLICT, 'Bid refused', $cause->getMessage()),
                // An id that is not an id names no auction.
                $cause instanceof InvalidArgumentException => $this->problem(Response::HTTP_NOT_FOUND, 'No such auction', 'No auction with that id.'),
                default => $this->translate($e),
            };
        }

        $receipt = $envelope->last(HandledStamp::class)?->getResult();

        if (!$receipt instanceof BidReceipt) {
            throw new LogicException('PlaceBid must be handled by exactly one handler returning a BidReceipt.');
        }

        return new JsonResponse([
            'bidId' => $receipt->bidId,
            'amountMinor' => $receipt->amountMinor,
            'currency' => $receipt->currency,
            'sequence' => $receipt->sequence,
            'endsAt' => $this->format($receipt->endsAt),
            'minimumNextBidMinor' => $receipt->minimumNextBidMinor,
        ], Response::HTTP_CREATED);
    }

    /**
     * Milliseconds, always. A client correcting its clock from serverTime
     * gains nothing from a correction rounded to the second.
     */
    private function format(DateTimeImmutable $moment): string
    {
        return $moment->format(DateTimeInterface::RFC3339_EXTENDED);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws InvalidArgumentException
     */
    private function moment(array $payload, string $key): DateTimeImmutable
    {
        $value = $payload[$key] ?? null;

        if (!\is_string($value) || 1 !== preg_match(self::MOMENT, $value)) {
            throw new InvalidArgumentException(\sprintf(
                '%s must be a moment with its offset, such as 2026-12-18T12:00:00+00:00.',
                $key,
            ));
        }

        return new DateTimeImmutable($value);
    }

    /**
     * An integer in the JSON, not a string that looks like one and not a
     * number with a fraction. Money arrives as minor units precisely so that
     * no float is ever involved, and "1000.0" is where one gets back in.
     *
     * @param array<string, mixed> $payload
     *
     * @throws InvalidArgumentException
     */
    private function wholeNumber(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;

        if (!\is_int($value)) {
            throw new InvalidArgumentException(\sprintf('%s must be a whole number of minor units.', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $softClose
     *
     * @throws InvalidArgumentException
     */
    private function seconds(array $softClose, string $key): ?int
    {
        $value = $softClose[$key] ?? null;

        if (null === $value) {
            return null;
        }

        if (!\is_int($value)) {
            throw new InvalidArgumentException(\sprintf('softClose.%s must be a whole number of seconds.', $key));
        }

        return $value;
    }

    private function translate(HandlerFailedException $exception): JsonResponse
    {
        $cause = $exception->getPrevious() ?? $exception;

        return match (true) {
            $cause instanceof AuctionNotFound => $this->problem(
                Response::HTTP_NOT_FOUND,
                'No such auction',
                $cause->getMessage(),
            ),
            // The request that lost a race: it passed the handler's check at
            // the same instant as another and was stopped by the index. The
            // answer is the one the check would have given a moment later.
            $cause instanceof UniqueConstraintViolationException => $this->problem(
                Response::HTTP_CONFLICT,
                'Lot already on sale',
                AuctionRejected::lotAlreadyOnSale()->getMessage(),
            ),
            $cause instanceof AuctionRejected => $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Auction refused',
                $cause->getMessage(),
            ),
            default => throw $exception,
        };
    }

    /**
     * RFC 9457 Problem Details, same shape as every other error this API
     * returns.
     */
    private function problem(int $status, string $title, string $detail): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail],
            $status,
            ['Content-Type' => 'application/problem+json'],
        );
    }
}
