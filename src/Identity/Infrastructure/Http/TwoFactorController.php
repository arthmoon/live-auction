<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Command\BeginTwoFactorEnrolment;
use App\Identity\Application\Command\ConfirmTwoFactorEnrolment;
use App\Identity\Application\Command\DisableTwoFactor;
use App\Identity\Application\Command\RegenerateRecoveryCodes;
use App\Identity\Application\Port\NewTotpSecret;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Exception\TwoFactorFailure;
use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Infrastructure\Security\SecurityUser;
use LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Enrolment, confirmation and removal. All three are behind the firewall and
 * all three act on the caller's own account: the user id comes from the token
 * and never from the request, or an endpoint that takes an id becomes a way to
 * put your authenticator on someone else's account.
 */
#[AsController]
final class TwoFactorController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    /**
     * The only moment the secret is visible. It is returned, not stored in any
     * readable form, and asking again starts a new enrolment rather than
     * showing this one a second time.
     */
    #[Route('/api/2fa/enrolment', name: 'identity_2fa_begin', methods: ['POST'])]
    public function begin(#[CurrentUser] SecurityUser $user): JsonResponse
    {
        try {
            $secret = $this->handle(new BeginTwoFactorEnrolment($user->userId));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!$secret instanceof NewTotpSecret) {
            throw new LogicException('BeginTwoFactorEnrolment must return a NewTotpSecret.');
        }

        return new JsonResponse([
            'provisioningUri' => $secret->provisioningUri,
            'sharedSecret' => $secret->sharedSecret,
        ], Response::HTTP_CREATED);
    }

    /**
     * Confirmation is what switches the second factor on, and it needs a code
     * the enrolled authenticator produced — a scanned QR code is not evidence
     * that the phone and the server agree.
     */
    #[Route('/api/2fa/enrolment/confirm', name: 'identity_2fa_confirm', methods: ['POST'])]
    public function confirm(#[CurrentUser] SecurityUser $user, Request $request): JsonResponse
    {
        try {
            $codes = $this->handle(new ConfirmTwoFactorEnrolment($user->userId, $this->code($request)));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!\is_array($codes)) {
            throw new LogicException('ConfirmTwoFactorEnrolment must return the recovery codes.');
        }

        // Shown once. There is no endpoint that lists them again, because a
        // list anyone with a live session can read is not a second factor.
        return new JsonResponse(['recoveryCodes' => $this->values($codes)], Response::HTTP_CREATED);
    }

    /**
     * A new list, shown once like the first one. Costs a code, because handing
     * ten fresh keys to whoever is holding a stolen session is the same thing
     * as handing over the account.
     */
    #[Route('/api/2fa/recovery-codes', name: 'identity_2fa_recovery_codes', methods: ['POST'])]
    public function recoveryCodes(#[CurrentUser] SecurityUser $user, Request $request): JsonResponse
    {
        try {
            $codes = $this->handle(new RegenerateRecoveryCodes($user->userId, $this->code($request)));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        if (!\is_array($codes)) {
            throw new LogicException('RegenerateRecoveryCodes must return the recovery codes.');
        }

        return new JsonResponse(['recoveryCodes' => $this->values($codes)], Response::HTTP_CREATED);
    }

    #[Route('/api/2fa', name: 'identity_2fa_disable', methods: ['DELETE'])]
    public function disable(#[CurrentUser] SecurityUser $user, Request $request): JsonResponse
    {
        try {
            $this->handle(new DisableTwoFactor($user->userId, $this->code($request)));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param array<mixed> $codes
     *
     * @return list<string>
     */
    private function values(array $codes): array
    {
        $values = [];
        foreach ($codes as $code) {
            if (!$code instanceof RecoveryCode) {
                throw new LogicException('A handler that returns recovery codes must return RecoveryCode objects.');
            }

            $values[] = $code->value;
        }

        return $values;
    }

    private function code(Request $request): string
    {
        /** @var array{code?: mixed} $payload */
        $payload = '' === $request->getContent() ? [] : $request->toArray();

        return \is_string($payload['code'] ?? null) ? $payload['code'] : '';
    }

    private function translate(HandlerFailedException $exception): JsonResponse
    {
        $cause = $exception->getPrevious() ?? $exception;

        if (!$cause instanceof TwoFactorFailed) {
            throw $exception;
        }

        return match ($cause->failure) {
            // Wrong, already spent, too far from now: one answer. Anything
            // finer describes our clock window to whoever is replaying codes.
            TwoFactorFailure::Code => $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Invalid code',
                'That code is not valid right now.',
            ),
            TwoFactorFailure::State => $this->problem(
                Response::HTTP_CONFLICT,
                'Not possible in this state',
                $cause->getMessage(),
            ),
            TwoFactorFailure::Policy => $this->problem(
                Response::HTTP_FORBIDDEN,
                'Not allowed',
                $cause->getMessage(),
            ),
            // Said plainly, and with the status that means it: someone locked
            // out needs to know to wait rather than to keep trying, and
            // whoever caused it already knows what they did.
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
