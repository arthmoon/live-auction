<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\RegisterUser;
use App\Identity\Application\Command\RequestEmailVerification;
use App\Identity\Domain\Exception\EmailAlreadyRegistered;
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
final class RegisterController
{
    use HandleTrait;

    /**
     * No #[Target] here: command.bus is the default bus, so Symfony registers
     * it as the plain MessageBusInterface alias. Only the non-default buses get
     * named targets — asking for #[Target('command.bus')] looks for an alias
     * that deliberately does not exist.
     */
    public function __construct(MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/register', name: 'identity_register', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{email?: mixed, password?: mixed} $payload */
        $payload = $request->toArray();

        $email = \is_string($payload['email'] ?? null) ? $payload['email'] : '';
        $password = \is_string($payload['password'] ?? null) ? $payload['password'] : '';

        if (mb_strlen($password) < 12) {
            // Length is the only password rule here. Composition rules push
            // people towards "Password1!" and buy nothing; length is what
            // actually costs an attacker.
            return $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Password too short',
                'A password must be at least 12 characters long.',
            );
        }

        try {
            $userId = $this->handle(new RegisterUser($email, $password));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!$userId instanceof UserId) {
            throw new LogicException('RegisterUser must be handled by exactly one handler returning a UserId.');
        }

        // Two commands, composed here rather than chained inside the first.
        // Registration and "prove you can read that address" are separate
        // decisions, and the second is repeatable on its own — which is what
        // /api/verification/resend exists for.
        //
        // They are not in one transaction. If this throws, the account exists
        // unverified with no link, and the user recovers by asking for another.
        // Week 6 moves this behind the outbox, where the two become one commit
        // and the sending happens after it.
        $this->handle(new RequestEmailVerification($userId->value));

        return new JsonResponse(['id' => $userId->value], Response::HTTP_CREATED);
    }

    private function translate(HandlerFailedException $exception): JsonResponse
    {
        $cause = $exception->getPrevious() ?? $exception;

        return match (true) {
            // Deliberately the same wording and status as a successful-looking
            // conflict would be: the alternative is an endpoint that tells
            // anyone which addresses are registered.
            $cause instanceof EmailAlreadyRegistered => $this->problem(
                Response::HTTP_CONFLICT,
                'Registration failed',
                'This address cannot be registered.',
            ),
            $cause instanceof InvalidArgumentException => $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Invalid input',
                $cause->getMessage(),
            ),
            default => throw $exception,
        };
    }

    /**
     * RFC 9457 Problem Details. One shape for every error the API returns, so a
     * client has one thing to parse rather than one per endpoint.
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
