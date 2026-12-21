<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Idempotency;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a request safe to send twice.
 *
 * A bid that timed out on the way back has either been taken or not, and the
 * bidder cannot tell which. Sending it again must give the answer the first
 * one got — the same receipt, or the same refusal — and must not bid twice.
 *
 * The key is written first, in the same transaction as the work it guards,
 * and that one decision carries the design:
 *
 * - A second request with the same key, arriving while the first is still
 *   running, stops at Postgres's unique index and waits. When the first
 *   commits, the second finds its answer; if the first rolls back, the key
 *   is gone and the second does the work itself. Nothing here locks or
 *   polls — the index does the waiting.
 * - There is no moment at which the work is done and the answer not yet
 *   written down. A crash between the two is a crash inside one transaction,
 *   and takes both with it.
 *
 * A refusal is an answer and is kept: the same bid sent again is told the
 * same thing, even if the auction has moved on since. An unexpected failure
 * is not — it rolls the key back with everything else, so that trying again
 * means trying again.
 *
 * Keys belong to an account. Without that, anyone who guessed or saw a key
 * could replay somebody else's request and read somebody else's answer.
 *
 * Written with SQL rather than mapped, like Messenger's queue table: the
 * insert that waits on a conflict is the whole mechanism, and Doctrine's
 * unit of work has no way to say it.
 */
final readonly class IdempotentRequests
{
    public const string HEADER = 'Idempotency-Key';

    /** Set on an answer that is a replay of an earlier one, so a client can tell. */
    public const string REPLAYED = 'Idempotent-Replayed';

    private const int MAX_KEY_LENGTH = 255;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {}

    /**
     * @param callable(): JsonResponse $handle the request's real work, which
     *                                         returns its answer or throws
     */
    public function handle(string $owner, ?string $key, string $fingerprint, callable $handle): JsonResponse
    {
        if (null === $key || '' === $key) {
            return $this->problem(Response::HTTP_BAD_REQUEST, \sprintf('The %s header is required: it is what makes this request safe to send again.', self::HEADER));
        }

        if (\strlen($key) > self::MAX_KEY_LENGTH || 1 !== preg_match('/^[\x21-\x7E]+$/', $key)) {
            return $this->problem(Response::HTTP_BAD_REQUEST, \sprintf('An %s is up to %d visible ASCII characters.', self::HEADER, self::MAX_KEY_LENGTH));
        }

        $fingerprint = hash('sha256', $fingerprint);

        return $this->connection->transactional(function () use ($owner, $key, $fingerprint, $handle): JsonResponse {
            $claimed = $this->connection->executeStatement(
                'INSERT INTO idempotency_keys (owner, idempotency_key, fingerprint, created_at)
                 VALUES (:owner, :key, :fingerprint, :at)
                 ON CONFLICT (owner, idempotency_key) DO NOTHING',
                [
                    'owner' => $owner,
                    'key' => $key,
                    'fingerprint' => $fingerprint,
                    'at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
                ],
            );

            if (0 === $claimed) {
                return $this->replay($owner, $key, $fingerprint);
            }

            $response = $handle();

            $this->connection->executeStatement(
                'UPDATE idempotency_keys
                    SET response_status = :status, response_body = :body
                  WHERE owner = :owner AND idempotency_key = :key',
                [
                    'status' => $response->getStatusCode(),
                    'body' => (string) $response->getContent(),
                    'owner' => $owner,
                    'key' => $key,
                ],
            );

            return $response;
        });
    }

    /**
     * The row is committed and complete by the time anyone can read it: the
     * insert above waited for exactly that.
     */
    private function replay(string $owner, string $key, string $fingerprint): JsonResponse
    {
        /** @var array{fingerprint: string, response_status: int, response_body: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT fingerprint, response_status, response_body FROM idempotency_keys WHERE owner = :owner AND idempotency_key = :key',
            ['owner' => $owner, 'key' => $key],
        );

        if (false === $row) {
            // Unreachable while the row is only ever removed by expiry, and
            // stated rather than assumed: a key that vanished between the
            // conflict and this read must not be answered as if it existed.
            return $this->problem(Response::HTTP_CONFLICT, 'That request was seen but its answer is no longer kept. Send it with a new key.');
        }

        // Same key, different request: almost certainly a client reusing a
        // key by mistake. Answering with the stored response would tell it
        // its new request succeeded when it was never run.
        if (!hash_equals($row['fingerprint'], $fingerprint)) {
            return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, \sprintf('This %s was already used for a different request.', self::HEADER));
        }

        $response = JsonResponse::fromJsonString($row['response_body'], $row['response_status']);
        $response->headers->set(self::REPLAYED, 'true');

        if ($row['response_status'] >= 400) {
            $response->headers->set('Content-Type', 'application/problem+json');
        }

        return $response;
    }

    private function problem(int $status, string $detail): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'title' => 'Idempotency', 'status' => $status, 'detail' => $detail],
            $status,
            ['Content-Type' => 'application/problem+json'],
        );
    }
}
