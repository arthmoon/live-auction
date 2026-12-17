<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\CompleteTwoFactorChallenge;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Exception\TwoFactorFailure;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Infrastructure\Security\SecurityUser;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The second half of a sign-in.
 *
 * Open to anyone, because whoever needs it is by definition not authenticated
 * yet. What stands in for authentication is the challenge: it was issued to
 * one account seconds ago, it is single-use, and it is worthless on its own.
 */
#[AsController]
final class TwoFactorLoginController
{
    use HandleTrait;

    public function __construct(
        MessageBusInterface $commandBus,
        private readonly UserRepository $users,
        private readonly JWTTokenManagerInterface $tokens,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/login/2fa', name: 'identity_login_two_factor', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{challenge?: mixed, code?: mixed, recoveryCode?: mixed} $payload */
        $payload = $request->toArray();

        try {
            $userId = $this->handle(new CompleteTwoFactorChallenge(
                $this->string($payload, 'challenge'),
                $this->string($payload, 'code'),
                $this->string($payload, 'recoveryCode'),
            ));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!$userId instanceof UserId) {
            throw new LogicException('CompleteTwoFactorChallenge must be handled by exactly one handler returning a UserId.');
        }

        // Issued here rather than by the firewall: nothing about this request
        // went through an authenticator, and the thing being proved — a code
        // from an authenticator app — is not a credential Symfony knows about.
        return new JsonResponse([
            'token' => $this->tokens->create(SecurityUser::fromDomain($this->users->get($userId))),
        ]);
    }

    /**
     * @param array{challenge?: mixed, code?: mixed, recoveryCode?: mixed} $payload
     */
    private function string(array $payload, string $key): string
    {
        return \is_string($payload[$key] ?? null) ? $payload[$key] : '';
    }

    private function translate(HandlerFailedException $exception): JsonResponse
    {
        $cause = $exception->getPrevious() ?? $exception;

        if (!$cause instanceof TwoFactorFailed) {
            throw $exception;
        }

        return match ($cause->failure) {
            // Wrong code, spent code, code from outside the window: one answer.
            TwoFactorFailure::Code => $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Invalid code',
                'That code is not valid right now.',
            ),
            // Unknown, expired or already-used challenge, and an account
            // suspended between the two steps. Specific, because the person
            // has to be told to start the sign-in again rather than to look
            // for a better code.
            TwoFactorFailure::State => $this->problem(
                Response::HTTP_CONFLICT,
                'Start again',
                $cause->getMessage(),
            ),
            TwoFactorFailure::Policy => $this->problem(
                Response::HTTP_FORBIDDEN,
                'Not allowed',
                $cause->getMessage(),
            ),
            TwoFactorFailure::Throttled => $this->problem(
                Response::HTTP_TOO_MANY_REQUESTS,
                'Too many attempts',
                $cause->getMessage(),
            ),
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
