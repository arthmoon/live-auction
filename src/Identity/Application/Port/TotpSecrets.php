<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Model\Email;
use App\Identity\Domain\Model\SealedSecret;

/**
 * Everything about a TOTP secret that needs the key: making one, describing it
 * to an authenticator app, and turning it back into codes.
 *
 * The domain holds the sealed secret and the policy. This holds RFC 6238 and
 * the key, and neither side can do the other's job.
 */
interface TotpSecrets
{
    public function create(Email $account): NewTotpSecret;

    /**
     * Which time step, if any, within $window steps of $currentStep produces
     * this code. Null when none does.
     *
     * Returns the step rather than a boolean because the aggregate needs to
     * know *which* code was accepted to stop it being replayed, and a yes/no
     * answer throws that away.
     *
     * An empty code is the caller's to reject before asking: there is no step
     * that produces one, so reaching here with it means a request body was
     * taken at face value.
     */
    public function matchingStep(SealedSecret $secret, string $code, int $currentStep, int $window): ?int;
}
