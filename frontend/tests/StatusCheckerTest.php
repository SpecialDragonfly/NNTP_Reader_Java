<?php

declare(strict_types=1);

namespace Reader\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Reader\StatusChecker;

final class StatusCheckerTest extends TestCase
{
    private static function client(Response|\Throwable $reply): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler([$reply]))]);
    }

    private static function workingDb(): callable
    {
        return static function (): PDO {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $pdo;
        };
    }

    private static function brokenDb(): callable
    {
        return static fn (): PDO => throw new PDOException('getaddrinfo for db failed');
    }

    private static function health(int $code, string $status, string $db): Response
    {
        return new Response($code, ['Content-Type' => 'application/json'],
            json_encode(['status' => $status, 'db' => $db, 'nntp' => 'not checked']));
    }

    public function testAllHealthy(): void
    {
        $s = (new StatusChecker(self::client(self::health(200, 'ok', 'ok')), 'http://backend:8080', self::workingDb()))->check();

        self::assertTrue($s['backend']->ok);
        self::assertSame('OK', $s['backend']->text);
        self::assertNull($s['backend']->detail);
        self::assertTrue($s['db']->ok);
        self::assertSame('OK', $s['db']->text);
        self::assertFalse($s['nntp']->ok);
        self::assertSame('not checked', $s['nntp']->text);
    }

    public function testDegradedBackendStillCountsAsUpAndDbDown(): void
    {
        $s = (new StatusChecker(self::client(self::health(503, 'degraded', 'down')), 'http://backend:8080', self::brokenDb()))->check();

        self::assertTrue($s['backend']->ok);
        self::assertStringContainsString('degraded', (string) $s['backend']->detail);
        self::assertFalse($s['db']->ok);
        self::assertSame('down', $s['db']->text);
        self::assertStringContainsString('getaddrinfo', (string) $s['db']->detail);
    }

    public function testUnreachableBackend(): void
    {
        $err = new ConnectException('Connection refused', new Request('GET', 'http://backend:8080/health'));
        $s = (new StatusChecker(self::client($err), 'http://backend:8080', self::workingDb()))->check();

        self::assertFalse($s['backend']->ok);
        self::assertSame('down', $s['backend']->text);
        self::assertSame('unknown', $s['nntp']->text);
        self::assertTrue($s['db']->ok, 'DB is checked independently of the backend');
    }

    public function testNonJsonReplyIsTreatedAsDown(): void
    {
        $s = (new StatusChecker(self::client(new Response(502, [], '<html>Bad gateway</html>')), 'http://backend:8080', self::workingDb()))->check();

        self::assertFalse($s['backend']->ok);
        self::assertStringContainsString('502', (string) $s['backend']->detail);
    }
}
