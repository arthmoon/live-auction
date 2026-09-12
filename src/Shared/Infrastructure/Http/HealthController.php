<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class HealthController
{
    public function __construct(
        private ClockInterface $clock,
        private WorkerLifetime $lifetime,
    ) {
    }

    #[Route('/_health', name: 'health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return new JsonResponse([
            'status' => 'ok',
            'time' => $this->clock->now()->format(DATE_RFC3339_EXTENDED),
        ]);
    }

    /**
     * Diagnostics for the long-running worker.
     *
     * `requests_served` climbing while `memory_mb` stays flat is what a healthy
     * worker looks like. Memory climbing with it is a leak, and finding it is
     * the point of tests/Integration/WorkerStateLeakTest.php.
     */
    #[Route('/_health/worker', name: 'health_worker', methods: ['GET'])]
    public function worker(): JsonResponse
    {
        return new JsonResponse([
            'pid' => getmypid(),
            'requests_served' => $this->lifetime->recordRequest(),
            'memory_mb' => round(memory_get_usage(true) / 1048576, 2),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
        ]);
    }
}
