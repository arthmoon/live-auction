<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\VerifyEmail;
use App\Identity\Domain\Exception\VerificationFailed;
use App\Identity\Domain\Model\UserId;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class VerifyEmailController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    /**
     * POST, not GET. The link in the email points at the frontend, which calls
     * this — because a GET that activates an account is followed by every mail
     * client's link prefetcher, and the person never sees the page that did it.
     */
    #[Route('/api/verification/confirm', name: 'identity_verify_email', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{token?: mixed} $payload */
        $payload = $request->toArray();
        $token = \is_string($payload['token'] ?? null) ? $payload['token'] : '';

        try {
            $userId = $this->handle(new VerifyEmail($token));
        } catch (HandlerFailedException $e) {
            $cause = $e->getPrevious() ?? $e;

            // Unknown, expired and already-used all answer the same way. The
            // reason is in the exception message, which reaches the log; it
            // does not reach the response. See docs/adr/0007.
            if ($cause instanceof VerificationFailed || $cause instanceof InvalidArgumentException) {
                return new JsonResponse(
                    [
                        'type' => 'about:blank',
                        'title' => 'Verification failed',
                        'status' => Response::HTTP_GONE,
                        'detail' => 'This link is not valid. Request a new one.',
                    ],
                    Response::HTTP_GONE,
                    ['Content-Type' => 'application/problem+json'],
                );
            }

            throw $e;
        }

        if (!$userId instanceof UserId) {
            throw new LogicException('VerifyEmail must be handled by exactly one handler returning a UserId.');
        }

        return new JsonResponse(['id' => $userId->value, 'status' => 'active']);
    }
}
