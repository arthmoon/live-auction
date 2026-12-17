<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Command\IssueTwoFactorChallenge;
use App\Identity\Domain\Model\OneTimeToken;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Stands where lexik's own success handler used to, and steps aside when there
 * is nothing to ask for.
 *
 * This is the whole of "the password is not the sign-in any more". A correct
 * password reaches here; whether it leaves with a token depends on the answer
 * from the domain, which this class does not second-guess — it asks, and
 * either delegates or hands back a challenge.
 */
/*
 * Not readonly, unlike almost everything else here: HandleTrait declares a
 * mutable $messageBus, and a readonly class may not use such a trait. The
 * controllers have the same shape for the same reason.
 */
final class TwoFactorAwareSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    use HandleTrait;

    public function __construct(
        private readonly AuthenticationSuccessHandler $issueToken,
        MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $commandBus;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();

        // Any other kind of user is not ours, and guessing what to do with one
        // is how a second factor gets skipped by an adapter nobody reviewed.
        if (!$user instanceof SecurityUser) {
            return $this->issueToken->onAuthenticationSuccess($request, $token);
        }

        $challenge = $this->handle(new IssueTwoFactorChallenge($user->userId));

        if (!$challenge instanceof OneTimeToken) {
            return $this->issueToken->onAuthenticationSuccess($request, $token);
        }

        // Deliberately not a token with a "half signed in" claim. This answer
        // carries nothing that any other endpoint will accept: the only thing
        // it opens is /api/login/2fa.
        return new JsonResponse([
            'twoFactorRequired' => true,
            'challenge' => $challenge->value,
        ]);
    }
}
