<?php

declare(strict_types=1);

namespace Reader\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Reader\App;
use Reader\StatusChecker;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AppTest extends TestCase
{
    private static function app(int $code, string $body, bool $dbUp): App
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([new Response($code, [], $body)]))]);
        $connect = $dbUp ? static fn (): PDO => new PDO('sqlite::memory:') : static fn (): PDO => throw new PDOException('no db');
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../templates'), ['strict_variables' => true]);
        return new App($twig, new StatusChecker($http, 'http://backend:8080', $connect));
    }

    public function testHomeShowsAllStatuses(): void
    {
        [$code, $html] = self::app(200, '{"status":"ok","db":"ok","nntp":"not checked"}', true)->handle('GET', '/');

        self::assertSame(200, $code);
        self::assertSame('Backend OK · DB OK · NNTP: not checked', trim(strip_tags(self::statusLine($html))));
    }

    public function testHomeShowsDbDown(): void
    {
        [, $html] = self::app(503, '{"status":"degraded","db":"down","nntp":"not checked"}', false)->handle('GET', '/');

        self::assertSame('Backend OK · DB down · NNTP: not checked', trim(strip_tags(self::statusLine($html))));
    }

    public function testUnknownRouteIs404(): void
    {
        [$code] = self::app(200, '{}', true)->handle('GET', '/nope');
        self::assertSame(404, $code);
    }

    private static function statusLine(string $html): string
    {
        self::assertSame(1, preg_match('#<p class="status" id="status">(.*?)</p>#s', $html, $m));
        return $m[1];
    }
}
