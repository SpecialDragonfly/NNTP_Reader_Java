<?php

declare(strict_types=1);

namespace Reader;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use PDO;
use Throwable;

/**
 * Checks the backend (GET /health), the database (own PDO connection) and reports NNTP status as the backend sees it.
 */
final class StatusChecker
{
    /** @param callable(): PDO $connect */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $backendUrl,
        private $connect,
    ) {
    }

    /** @return array{backend: Status, db: Status, nntp: Status} */
    public function check(): array
    {
        $health = $this->fetchHealth();
        return [
            'backend' => $this->backendStatus($health),
            'db' => $this->dbStatus(),
            'nntp' => $this->nntpStatus($health),
        ];
    }

    /** @return array{reachable: bool, body: array<string, mixed>, error: ?string} */
    private function fetchHealth(): array
    {
        try {
            // 503 is a valid answer ("degraded"), so don't throw on HTTP errors.
            $res = $this->http->request('GET', rtrim($this->backendUrl, '/') . '/health', [
                'http_errors' => false,
                'timeout' => 3,
                'connect_timeout' => 2,
            ]);
            $body = json_decode((string) $res->getBody(), true);
            if (!is_array($body) || !isset($body['status'])) {
                return ['reachable' => false, 'body' => [], 'error' => 'unexpected reply (HTTP ' . $res->getStatusCode() . ')'];
            }
            return ['reachable' => true, 'body' => $body, 'error' => null];
        } catch (GuzzleException $e) {
            return ['reachable' => false, 'body' => [], 'error' => 'unreachable'];
        }
    }

    /** @param array{reachable: bool, body: array<string, mixed>, error: ?string} $health */
    private function backendStatus(array $health): Status
    {
        if (!$health['reachable']) {
            return new Status('Backend', false, 'down', $health['error']);
        }
        $detail = ($health['body']['status'] ?? null) === 'ok' ? null : 'degraded: backend reports DB ' . ($health['body']['db'] ?? '?');
        return new Status('Backend', true, 'OK', $detail);
    }

    private function dbStatus(): Status
    {
        try {
            $pdo = ($this->connect)();
            $pdo->query('SELECT 1')->fetchColumn();
            return new Status('DB', true, 'OK');
        } catch (Throwable $e) {
            return new Status('DB', false, 'down', $e->getMessage());
        }
    }

    /** @param array{reachable: bool, body: array<string, mixed>, error: ?string} $health */
    private function nntpStatus(array $health): Status
    {
        if (!$health['reachable']) {
            return new Status('NNTP', false, 'unknown', 'backend unreachable');
        }
        $nntp = (string) ($health['body']['nntp'] ?? 'unknown');
        return new Status('NNTP', $nntp === 'ok', $nntp);
    }
}
