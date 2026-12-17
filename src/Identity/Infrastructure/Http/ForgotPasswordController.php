<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\RequestPasswordReset;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class ForgotPasswordController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    /**
     * Always 202, with no body and no branches.
     *
     * Unregistered address, suspended account, malformed input — all of them
     * are handled inside the handler by doing nothing, so there is no status
     * code, message or shape here that could differ between them. That is the
     * whole point: this endpoint is open to anyone, and an answer that varies
     * turns it into a way to enumerate which addresses have accounts.
     *
     * Response time still varies — a real address does a write and a send, a
     * stranger's does neither. Moving the send behind the outbox in week 6
     * closes most of that gap; see docs/adr/0011.
     */
    #[Route('/api/password/forgot', name: 'identity_forgot_password', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{email?: mixed} $payload */
        $payload = $request->toArray();
        $email = \is_string($payload['email'] ?? null) ? $payload['email'] : '';

        $this->handle(new RequestPasswordReset($email));

        return new JsonResponse(null, Response::HTTP_ACCEPTED);
    }
}
