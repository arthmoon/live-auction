<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Http;

use App\Catalog\Application\Command\ApproveLot;
use App\Catalog\Application\Command\ConfirmImageUpload;
use App\Catalog\Application\Command\DraftLot;
use App\Catalog\Application\Command\ImageUpload;
use App\Catalog\Application\Command\RejectLot;
use App\Catalog\Application\Command\RequestImageUpload;
use App\Catalog\Application\Command\ReviseLot;
use App\Catalog\Application\Command\SubmitLotForReview;
use App\Catalog\Application\Command\WithdrawLot;
use App\Catalog\Application\Query\ListLotsAwaitingReview;
use App\Catalog\Application\Query\ListMyLots;
use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Exception\ImageRefused;
use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotId;
use App\Shared\Contract\Identity\AuthenticatedUser;
use InvalidArgumentException;
use LogicException;
use Symfony\Bundle\SecurityBundle\Security;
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
 * A seller's own lots, and a curator's queue.
 *
 * The caller arrives as AuthenticatedUser — Shared's contract — rather than as
 * Identity's SecurityUser. Catalog may not see another context's classes, and
 * the one thing it needs from the firewall is an id.
 */
#[AsController]
final readonly class LotController
{
    public function __construct(
        private MessageBusInterface $commandBus,
        #[Target('query.bus')]
        private MessageBusInterface $queryBus,
        private Security $security,
    ) {}

    #[Route('/api/catalog/lots', name: 'catalog_draft_lot', methods: ['POST'])]
    #[IsGranted('ROLE_SELLER')]
    public function draft(#[CurrentUser] AuthenticatedUser $user, Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->toArray();

        try {
            $id = $this->dispatch(new DraftLot(
                $user->id(),
                $this->string($payload, 'categoryId'),
                $this->string($payload, 'title'),
                $this->string($payload, 'description'),
                $this->int($payload, 'startingPriceMinor'),
                $this->string($payload, 'currency'),
                $this->optionalInt($payload, 'reservePriceMinor'),
            ));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!$id instanceof LotId) {
            throw new LogicException('DraftLot must be handled by exactly one handler returning a LotId.');
        }

        return new JsonResponse(['id' => $id->value], Response::HTTP_CREATED);
    }

    #[Route('/api/catalog/lots/{id}', name: 'catalog_revise_lot', methods: ['PUT'])]
    #[IsGranted('ROLE_SELLER')]
    public function revise(string $id, #[CurrentUser] AuthenticatedUser $user, Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->toArray();

        try {
            $this->dispatch(new ReviseLot(
                $id,
                $user->id(),
                $this->string($payload, 'categoryId'),
                $this->string($payload, 'title'),
                $this->string($payload, 'description'),
                $this->int($payload, 'startingPriceMinor'),
                $this->string($payload, 'currency'),
                $this->optionalInt($payload, 'reservePriceMinor'),
            ));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * POST to a sub-resource rather than PATCH with a status field. "Submitted
     * for review" is a thing that happens, not a column the client sets, and
     * an endpoint that takes the next status invites a client to pick
     * "approved".
     */
    #[Route('/api/catalog/lots/{id}/submission', name: 'catalog_submit_lot', methods: ['POST'])]
    #[IsGranted('ROLE_SELLER')]
    public function submit(string $id, #[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        try {
            $this->dispatch(new SubmitLotForReview($id, $user->id()));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * A seller withdraws their own; a curator withdraws any. Which of the two
     * is calling is decided here, where the roles are known, and the handler
     * only learns whether ownership was claimed.
     */
    #[Route('/api/catalog/lots/{id}', name: 'catalog_withdraw_lot', methods: ['DELETE'])]
    #[IsGranted('ROLE_SELLER')]
    public function withdraw(string $id, #[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        // A curator claims no ownership, so the handler never checks it. An
        // admin also holds ROLE_SELLER, which is why the route's own guard
        // lets them through and this line is what separates the two.
        $claimsOwnership = !$this->security->isGranted('ROLE_ADMIN');

        try {
            $this->dispatch(new WithdrawLot($id, $claimsOwnership ? $user->id() : ''));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Hands out permission to write one object into our bucket, and nothing
     * else: the bytes go from the browser to the store without passing through
     * PHP. The row exists before the file does, which is the only way to tell
     * a file we asked for from one somebody pushed into the bucket.
     */
    #[Route('/api/catalog/lots/{id}/images', name: 'catalog_request_image_upload', methods: ['POST'])]
    #[IsGranted('ROLE_SELLER')]
    public function requestImageUpload(string $id, #[CurrentUser] AuthenticatedUser $user, Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->toArray();

        try {
            $upload = $this->dispatch(new RequestImageUpload($id, $user->id(), $this->string($payload, 'contentType')));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!$upload instanceof ImageUpload) {
            throw new LogicException('RequestImageUpload must be handled by exactly one handler returning an ImageUpload.');
        }

        return new JsonResponse([
            'imageId' => $upload->imageId,
            'upload' => [
                'url' => $upload->ticket->url,
                'method' => 'PUT',
                // The browser must send these exactly: they are inside the
                // signature, so the store refuses anything else.
                'headers' => $upload->ticket->headers,
                'maxBytes' => $upload->ticket->maxBytes,
                'expiresAt' => $upload->ticket->expiresAt->format(DATE_RFC3339),
            ],
        ], Response::HTTP_CREATED);
    }

    /**
     * The browser says the upload finished. Nothing here opens the file — a
     * worker does that, off the request, because a seller should not wait for
     * ten megabytes to be decoded and because what the browser says is a claim
     * either way.
     */
    #[Route('/api/catalog/lots/{id}/images/{imageId}/confirmation', name: 'catalog_confirm_image_upload', methods: ['POST'])]
    #[IsGranted('ROLE_SELLER')]
    public function confirmImageUpload(string $id, string $imageId, #[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        try {
            $this->dispatch(new ConfirmImageUpload($id, $imageId, $user->id()));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        // Accepted, not OK: whether the photograph is shown is decided later.
        return new JsonResponse(null, Response::HTTP_ACCEPTED);
    }

    #[Route('/api/catalog/lots/mine', name: 'catalog_my_lots', methods: ['GET'])]
    #[IsGranted('ROLE_SELLER')]
    public function mine(#[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        return new JsonResponse(['lots' => $this->asJson($this->ask(new ListMyLots($user->id())))]);
    }

    #[Route('/api/catalog/review-queue', name: 'catalog_review_queue', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function queue(): JsonResponse
    {
        return new JsonResponse(['lots' => $this->asJson($this->ask(new ListLotsAwaitingReview()))]);
    }

    #[Route('/api/catalog/lots/{id}/approval', name: 'catalog_approve_lot', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function approve(string $id): JsonResponse
    {
        try {
            $this->dispatch(new ApproveLot($id));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/catalog/lots/{id}/rejection', name: 'catalog_reject_lot', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function reject(string $id, Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->toArray();

        try {
            $this->dispatch(new RejectLot($id, $this->string($payload, 'reason')));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    private function dispatch(object $command): mixed
    {
        return $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();
    }

    /**
     * @return list<Lot>
     */
    private function ask(object $query): array
    {
        $result = $this->queryBus->dispatch($query)->last(HandledStamp::class)?->getResult();

        if (!\is_array($result)) {
            throw new LogicException('A listing query must be handled by exactly one handler returning a list.');
        }

        $lots = [];
        foreach ($result as $lot) {
            if (!$lot instanceof Lot) {
                throw new LogicException('A listing query must return Lot objects.');
            }

            $lots[] = $lot;
        }

        return $lots;
    }

    /**
     * @param list<Lot> $lots
     *
     * @return list<array<string, mixed>>
     */
    private function asJson(array $lots): array
    {
        return array_map(
            static fn(Lot $lot): array => [
                'id' => $lot->id()->value,
                'categoryId' => $lot->categoryId()->value,
                'title' => $lot->title()->value,
                'description' => $lot->description()->value,
                'startingPriceMinor' => $lot->startingPrice()->minorAmount(),
                'reservePriceMinor' => $lot->reservePrice()?->minorAmount(),
                'currency' => $lot->startingPrice()->currency(),
                'status' => $lot->status()->value,
                'submittedAt' => $lot->submittedAt()?->format(DATE_RFC3339),
                'rejectionReason' => $lot->rejectionReason()?->value,
            ],
            $lots,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function string(array $payload, string $key): string
    {
        return \is_string($payload[$key] ?? null) ? $payload[$key] : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function int(array $payload, string $key): int
    {
        return \is_int($payload[$key] ?? null) ? $payload[$key] : 0;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalInt(array $payload, string $key): ?int
    {
        return \is_int($payload[$key] ?? null) ? $payload[$key] : null;
    }

    private function translate(HandlerFailedException $exception): JsonResponse
    {
        $cause = $exception->getPrevious() ?? $exception;

        return match (true) {
            // A lot that is not theirs answers the way a missing one does, so
            // the two arrive here as the same exception and leave as the same
            // status. See docs/adr/0007.
            $cause instanceof LotNotFound, $cause instanceof CategoryNotFound => $this->problem(
                Response::HTTP_NOT_FOUND,
                'Not found',
                $cause->getMessage(),
            ),
            $cause instanceof LotRejected, $cause instanceof ImageRefused, $cause instanceof InvalidArgumentException => $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Invalid input',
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
