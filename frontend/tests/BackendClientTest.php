<?php

declare(strict_types=1);

namespace Reader\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Reader\BackendClient;

final class BackendClientTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    private function client(Response|\Throwable ...$responses): BackendClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new BackendClient(new Client(['handler' => $stack]), 'http://backend:8080');
    }

    private const BY_ARTICLE = ['message_id' => '<a/b@x>', 'group' => 'alt.test', 'article' => '4294967296'];

    public function testOkByArticleNumber(): void
    {
        $r = $this->client(new Response(200, [], '{"headers":"H: v","body":"text"}'))->body(self::BY_ARTICLE);
        self::assertSame(BackendClient::OK, $r['status']);
        self::assertSame('H: v', $r['headers']);
        self::assertSame('text', $r['body']);
        self::assertSame('http://backend:8080/groups/alt.test/articles/4294967296/body', (string) $this->history[0]['request']->getUri());
    }

    public function testFallsBackToMessageIdAndEncodesIt(): void
    {
        $this->client(new Response(200, [], '{"headers":"","body":""}'))
            ->body(['message_id' => '<a/b?c#d@x>', 'group' => null, 'article' => null]);
        self::assertSame('/messages/%3Ca%2Fb%3Fc%23d%40x%3E/body', $this->history[0]['request']->getUri()->getPath());
    }

    public function testErrorMapping(): void
    {
        self::assertSame(BackendClient::NOT_CACHED,
            $this->client(new Response(404, [], '{"error":"not_cached"}'))->body(self::BY_ARTICLE)['status']);
        self::assertSame(BackendClient::UNKNOWN,
            $this->client(new Response(404, [], '{"error":"unknown_article"}'))->body(self::BY_ARTICLE)['status']);
        self::assertSame(BackendClient::UNKNOWN,
            $this->client(new Response(404, [], '{"error":"unknown_group"}'))->body(self::BY_ARTICLE)['status']);

        $r = $this->client(new Response(404, [], '<html>proxy</html>'))->body(self::BY_ARTICLE);
        self::assertSame(BackendClient::UNREACHABLE, $r['status']);
        self::assertSame('Backend returned HTTP 404', $r['detail']);

        $r = $this->client(new Response(200, [], '{"body":null}'))->body(self::BY_ARTICLE);
        self::assertSame(BackendClient::UNREACHABLE, $r['status']);
    }

    public function testConnectionFailure(): void
    {
        $r = $this->client(new ConnectException('refused', new PsrRequest('GET', '/')))->body(self::BY_ARTICLE);
        self::assertSame(BackendClient::UNREACHABLE, $r['status']);
        self::assertStringContainsString('refused', $r['detail']);
    }
}
