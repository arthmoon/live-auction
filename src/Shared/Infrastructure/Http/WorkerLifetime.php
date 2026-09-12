<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

/**
 * Counts how many requests this particular worker process has served.
 *
 * Under PHP-FPM this would answer 1, forever. Under RoadRunner it climbs,
 * because the process survives the request. That single number is the whole
 * mental shift this project makes: services are no longer born and buried
 * with each request, and anything they accumulate accumulates for real.
 */
final class WorkerLifetime
{
    private int $requestsServed = 0;

    public function recordRequest(): int
    {
        return ++$this->requestsServed;
    }

    public function requestsServed(): int
    {
        return $this->requestsServed;
    }
}
