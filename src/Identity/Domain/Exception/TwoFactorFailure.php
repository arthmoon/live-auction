<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

/**
 * How much a failure is allowed to say, which is also the only thing the HTTP
 * layer needs to know about it.
 *
 * Three buckets rather than one answer for everything, because the reasons are
 * not alike. Telling a seller "your role may not do this" is help; telling
 * anyone "that code was right thirty seconds ago" is a description of our clock
 * window to whoever is replaying captured codes.
 */
enum TwoFactorFailure
{
    /**
     * Something about the code itself: wrong, already spent, too far from now.
     * All of them answer identically, so the caller cannot learn where the
     * window begins or ends.
     */
    case Code;

    /** The enrolment is not in the state this asks for. Safe to be specific. */
    case State;

    /** We will not do this, whatever the code says. Pointless to hide. */
    case Policy;

    /**
     * Too many wrong codes. Said plainly: the person who is locked out needs
     * to know to wait rather than to keep trying, and whoever caused it
     * already knows what they did.
     */
    case Throttled;
}
