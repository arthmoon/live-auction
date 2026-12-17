<?php

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Shared\Domain\Identity\AggregateId;

final readonly class TwoFactorChallengeId extends AggregateId {}
