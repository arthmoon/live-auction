<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Infrastructure\Security\SecurityUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The smallest possible thing behind the firewall. It exists so the slice has
 * a far end: register, sign in, and reach something that requires the token.
 */
#[AsController]
final class MeController
{
    #[Route('/api/me', name: 'identity_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] SecurityUser $user): JsonResponse
    {
        return new JsonResponse([
            'id' => $user->userId,
            'email' => $user->email,
            'roles' => $user->getRoles(),
            'canBid' => $user->canBid,
        ]);
    }
}
