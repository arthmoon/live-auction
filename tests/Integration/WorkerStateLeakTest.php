<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The test that exists because the runtime changed.
 *
 * Under PHP-FPM a leak is invisible: the process dies after every request and
 * takes the leak with it. Under RoadRunner the worker survives, so anything a
 * service accumulates — a growing array, an unclosed connection, a static cache,
 * a logger buffer nobody flushes — accumulates across hundreds of requests until
 * the supervisor kills the worker and someone starts debugging at 3 a.m.
 *
 * So: hammer one worker and assert the memory it holds stops growing.
 *
 * Run with:
 *   make serve-prod              # in one terminal
 *   RR_BASE_URL=http://127.0.0.1:8080 make test-integration
 */
#[Group('roadrunner')]
final class WorkerStateLeakTest extends TestCase
{
    private const int WARMUP_REQUESTS = 30;

    private const int MEASURED_REQUESTS = 200;

    /** Megabytes a worker may still gain after warm-up. Generous on purpose: we are hunting growth, not noise. */
    private const float ALLOWED_GROWTH_MB = 8.0;

    private string $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = getenv('RR_BASE_URL');

        if (false === $baseUrl || '' === $baseUrl) {
            self::markTestSkipped('Set RR_BASE_URL to run worker lifecycle tests (see `make serve-prod`).');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function testWorkerSurvivesRequestsWithoutGrowingMemory(): void
    {
        $client = HttpClient::create(['timeout' => 5]);

        $sample = function () use ($client): array {
            try {
                $response = $client->request('GET', $this->baseUrl . '/_health/worker');

                /** @var array{pid: int, requests_served: int, memory_mb: float} $data */
                $data = $response->toArray();

                return $data;
            } catch (TransportExceptionInterface $e) {
                self::markTestSkipped(\sprintf('RoadRunner is not reachable at %s: %s', $this->baseUrl, $e->getMessage()));
            }
        };

        for ($i = 0; $i < self::WARMUP_REQUESTS; ++$i) {
            $sample();
        }

        $baseline = $sample();

        $last = $baseline;
        for ($i = 0; $i < self::MEASURED_REQUESTS; ++$i) {
            $last = $sample();
        }

        self::assertGreaterThan(
            1,
            $last['requests_served'],
            'A worker serving exactly one request means this is not running under RoadRunner at all.',
        );

        $growth = $last['memory_mb'] - $baseline['memory_mb'];

        self::assertLessThanOrEqual(
            self::ALLOWED_GROWTH_MB,
            $growth,
            \sprintf(
                'Worker memory grew by %.2f MB over %d requests (%.2f -> %.2f MB). Something is surviving the request boundary.',
                $growth,
                self::MEASURED_REQUESTS,
                $baseline['memory_mb'],
                $last['memory_mb'],
            ),
        );
    }
}
