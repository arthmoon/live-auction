<?php

declare(strict_types=1);

namespace App\Auction\Domain\Model;

/**
 * Three states, and no "ending".
 *
 * The plan speaks of an auction that is ending, and so does the alerting, but
 * that is a question about the clock, not a fact about the row: an auction is
 * ending when the end is near. Storing it would mean a job that writes the
 * word at the right second, and a row that is wrong between that second and
 * the job actually running. Auction::isEnding() answers it instead.
 */
enum AuctionStatus: string
{
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Closed = 'closed';
}
