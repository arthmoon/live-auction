<?php

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\UserId;

interface TwoFactorRepository
{
    public function save(TwoFactor $twoFactor): void;

    /**
     * At most one per account: TOTP is the only method, so a second row would
     * be a second phone nobody asked for. The unique index on user_id is what
     * actually holds that, not this signature.
     */
    public function findForUser(UserId $userId): ?TwoFactor;

    /**
     * Starting over replaces what was there. An abandoned enrolment must not
     * outlive the attempt — and a confirmed one being replaced is a deliberate
     * "my phone changed", which the caller has already checked it may do.
     */
    public function remove(TwoFactor $twoFactor): void;
}
