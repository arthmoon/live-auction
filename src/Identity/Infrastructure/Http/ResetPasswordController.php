<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\ResetPassword;
use App\Identity\Domain\Exception\PasswordResetFailed;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class ResetPasswordController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    /**
     * POST, for the same reason as /api/verification/confirm: the link in the
     * mail points at the frontend, because a GET that sets a credential is a
     * GET that a mail client's prefetcher will follow.
     */
    #[Route('/api/password/reset', name: 'identity_reset_password', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{token?: mixed, password?: mixed} $payload */
        $payload = $request->toArray();
        $token = \is_string($payload['token'] ?? null) ? $payload['token'] : '';
        $password = \is_string($payload['password'] ?? null) ? $payload['password'] : '';

        try {
            $this->handle(new ResetPassword($token, $password));
        } catch (HandlerFailedException $e) {
            $cause = $e->getPrevious() ?? $e;

            return match (true) {
                // Unknown, malformed, expired, already used, and suspended
                // since the link was sent: one answer for all five. The reason
                // is in the exception message, which reaches the log and not
                // the response. See docs/adr/0007 and docs/adr/0011.
                $cause instanceof PasswordResetFailed => $this->problem(
                    Response::HTTP_GONE,
                    'Reset failed',
                    'This link is not valid. Request a new one.',
                ),
                // The one failure that is allowed to be specific, because it is
                // about what the person just typed and not about the link. The
                // handler checks it first, so the link is still unspent and the
                // person can simply try a longer password.
                $cause instanceof InvalidArgumentException => $this->problem(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'Invalid password',
                    $cause->getMessage(),
                ),
                default => throw $e,
            };
        }

        // No body. The id and the account's state are of no use to a client
        // whose next step is to sign in, and 204 says "done" without inviting
        // anyone to read something into the shape of the answer.
        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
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
