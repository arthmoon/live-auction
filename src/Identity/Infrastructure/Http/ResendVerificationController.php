<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\RequestEmailVerification;
use App\Identity\Infrastructure\Security\SecurityUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[AsController]
final class ResendVerificationController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    /**
     * Behind the firewall and addressed to the caller's own account: the user
     * id is taken from the token, never from the request. An endpoint that
     * accepts an id would send mail to an address of the caller's choosing.
     *
     * Always 202, whatever the account's state. The handler quietly does
     * nothing for an account that is already verified or suspended, and saying
     * which would answer a question the caller has no business asking.
     */
    #[Route('/api/verification/resend', name: 'identity_resend_verification', methods: ['POST'])]
    public function __invoke(#[CurrentUser] SecurityUser $user): JsonResponse
    {
        $this->handle(new RequestEmailVerification($user->userId));

        return new JsonResponse(null, Response::HTTP_ACCEPTED);
    }
}
