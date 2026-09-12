<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Smoke test with the kernel booted directly — no RoadRunner needed.
 * This is what CI runs to prove the container compiles and routing works.
 */
final class HealthTest extends WebTestCase
{
    public function testHealthEndpointRespondsOk(): void
    {
        $client = self::createClient();
        $client->request('GET', '/_health');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        /** @var array{status: string, time: string} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('ok', $payload['status']);
        self::assertNotEmpty($payload['time']);
    }
}
