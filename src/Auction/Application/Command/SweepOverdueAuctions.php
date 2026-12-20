<?php

declare(strict_types=1);

namespace App\Auction\Application\Command;

/**
 * Carries nothing: "look for what should have happened and did not" needs no
 * arguments. What counts as overdue is the handler's business.
 */
final readonly class SweepOverdueAuctions {}
