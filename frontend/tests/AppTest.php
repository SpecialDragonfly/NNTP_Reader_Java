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
use Reader\BackendClient;
use Reader\Request;
use Reader\StatusChecker;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AppTest extends TestCase
{
    private FakeStore $store;
    private MockHandler $mock;
    /** @var list<array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->store = new FakeStore();
        $this->store->groups = [['id' => 1, 'name' => 'mock.big', 'description' => 'Big & busy']];
        $this->mock = new MockHandler();
    }

    private function app(bool $dbUp = true): App
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(\GuzzleHttp\Middleware::history($this->history));
        $http = new Client(['handler' => $stack]);
        $connect = $dbUp ? static fn (): PDO => new PDO('sqlite::memory:') : static fn (): PDO => throw new PDOException('no db');
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../templates'), ['autoescape' => 'html', 'strict_variables' => true]);
        return new App($twig, new StatusChecker($http, 'http://backend:8080', $connect), $this->store, new BackendClient($http, 'http://backend:8080'));
    }

    /** @param array<string, string> $headers @param array<string, string> $post */
    private function get(string $uri, array $headers = [], string $method = 'GET', array $post = []): \Reader\Response
    {
        return $this->app()->handle(new Request($method, $uri, $headers, $post));
    }

    private const HTMX = ['hx-request' => 'true'];

    // --- home ---------------------------------------------------------------

    public function testHomeShowsAllStatusesAndGroups(): void
    {
        $this->mock->append(new Response(200, [], '{"status":"ok","db":"ok","nntp":"not checked"}'));
        $res = $this->get('/');

        self::assertSame(200, $res->status);
        self::assertSame('Backend OK · DB OK · NNTP: not checked', trim(strip_tags(self::statusLine($res->body))));
        self::assertStringContainsString('<a href="/g/mock.big">mock.big</a>', $res->body);
        self::assertStringContainsString('Big &amp; busy', $res->body);
    }

    public function testHomeShowsDbDown(): void
    {
        $this->mock->append(new Response(503, [], '{"status":"degraded","db":"down","nntp":"not checked"}'));
        $this->store->down = true;
        $res = $this->app(false)->handle(new Request('GET', '/'));

        self::assertSame(200, $res->status);
        self::assertSame('Backend OK · DB down · NNTP: not checked', trim(strip_tags(self::statusLine($res->body))));
        self::assertStringContainsString('Groups unavailable', $res->body);
    }

    public function testUnknownRouteIs404(): void
    {
        self::assertSame(404, $this->get('/nope')->status);
        self::assertSame(405, $this->get('/m/1/star')->status);
    }

    // --- threaded group view ------------------------------------------------

    public function testThreadsPageAndNextCursor(): void
    {
        $this->store->threadRows = [
            ['root' => 7, 'count' => 3, 'last_posted_at' => '2026-01-02 10:00:00', 'subject' => '<b>Hi</b>', 'from_name' => 'Bob'],
        ];
        $this->store->more = true;
        $res = $this->get('/g/mock.big');

        self::assertSame(200, $res->status);
        self::assertStringContainsString('&lt;b&gt;Hi&lt;/b&gt;', $res->body);
        self::assertStringContainsString('href="/t/7?g=mock.big"', $res->body);
        self::assertStringContainsString('?before=2026-01-02T10%3A00%3A00%2C7', $res->body);
        self::assertNull($this->store->lastCursor);
    }

    public function testThreadsCursorIsParsed(): void
    {
        $res = $this->get('/g/mock.big?before=2026-01-02T10:00:00,7');
        self::assertSame(200, $res->status);
        self::assertSame('2026-01-02T10:00:00,7', (string) $this->store->lastCursor);
        self::assertStringNotContainsString('rel="next"', $res->body);
    }

    public function testBadCursorIs400(): void
    {
        self::assertSame(400, $this->get('/g/mock.big?before=yesterday')->status);
        self::assertSame(400, $this->get("/g/mock.big?before=2026-01-02T10:00:00,1'%20OR%201=1")->status);
        self::assertSame(400, $this->get('/g/mock.big?before=none,1%0A')->status);
    }

    public function testUnknownGroupIs404(): void
    {
        self::assertSame(404, $this->get('/g/nope')->status);
        self::assertSame(404, $this->get('/g/nope/flat')->status);
    }

    public function testStoreFailureIs503(): void
    {
        $this->store->down = true;
        $res = $this->get('/g/mock.big');
        self::assertSame(503, $res->status);
        self::assertStringContainsString('database is unavailable', $res->body);
    }

    // --- flat view ----------------------------------------------------------

    public function testFlatShowsLargeArticleNumbersVerbatim(): void
    {
        $this->store->messages = [2 => FakeStore::msg(2, '<b@x>', null, ['article' => '18446744073709551615'])];
        $this->store->more = true;
        $res = $this->get('/g/mock.big/flat?before=18446744073709551616');

        self::assertSame(200, $res->status);
        self::assertSame('18446744073709551616', $this->store->lastBefore);
        self::assertStringContainsString('#18446744073709551615', $res->body);
        self::assertStringContainsString('flat?before=18446744073709551615', $res->body);
        self::assertStringContainsString('id="r2" class="unread"', $res->body);
        self::assertStringContainsString('hx-get="/m/2/body"', $res->body);
    }

    public function testBadArticleNumberIs400(): void
    {
        self::assertSame(400, $this->get('/g/mock.big/flat?before=-1')->status);
        self::assertSame(400, $this->get('/g/mock.big/flat?before=1e9')->status);
        self::assertSame(400, $this->get('/g/mock.big/flat?before=' . str_repeat('9', 21))->status);
        self::assertSame(400, $this->get('/g/mock.big/flat?before=10%0A')->status);
    }

    // --- thread view --------------------------------------------------------

    public function testThreadWithPhantomRootUsesFirstRealSubject(): void
    {
        $this->store->messages = [
            1 => FakeStore::msg(1, '<root@x>', null, ['is_phantom' => true, 'subject' => null, 'from_name' => null]),
            2 => FakeStore::msg(2, '<a@x>', '<root@x>', ['subject' => 'Re: Real']),
            3 => FakeStore::msg(3, '<b@x>', '<a@x>'),
        ];
        $res = $this->get('/t/1?g=mock.big');

        self::assertSame(200, $res->status);
        self::assertStringContainsString('<h1>Re: Real</h1>', $res->body);
        self::assertStringContainsString('(message not available)', $res->body);
        self::assertStringContainsString('class="msg d2"', $res->body);
    }

    public function testUnknownThreadIs404(): void
    {
        self::assertSame(404, $this->get('/t/99')->status);
        self::assertSame(404, $this->get('/t/0')->status);
        self::assertSame(404, $this->get('/t/99999999999999999999')->status);
        $this->store->messages = [1 => FakeStore::msg(1, '<a@x>')];
        self::assertSame(404, $this->get('/t/1?g=nope')->status);
    }

    // --- bodies -------------------------------------------------------------

    public function testBodyFragmentMarksReadAndEscapes(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>')];
        $this->store->locators = [5 => ['message_id' => '<m@x>', 'group' => 'mock.big', 'article' => '4294967300']];
        $this->mock->append(new Response(200, [], json_encode([
            'headers' => "Subject: <script>", 'body' => "> quoted <script>alert(1)</script>\nsee https://example.com/x.",
        ])));
        $res = $this->get('/m/5/body', self::HTMX);

        self::assertSame(200, $res->status);
        self::assertSame([5], $this->store->marked);
        self::assertStringContainsString('<span id="r5" class="read" hx-swap-oob="true"', $res->body);
        self::assertStringContainsString('<span class="q1">&gt; quoted &lt;script&gt;', $res->body);
        self::assertStringContainsString('Subject: &lt;script&gt;', $res->body);
        self::assertStringContainsString('<a href="https://example.com/x"', $res->body);
        self::assertStringNotContainsString('<script>', $res->body);
        self::assertStringNotContainsString('<html', $res->body);
        self::assertSame('/groups/mock.big/articles/4294967300/body', $this->history[0]['request']->getUri()->getPath());
    }

    public function testBodyAlreadyReadSendsNoOobMarker(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>', null, ['read' => true])];
        $this->store->locators = [5 => ['message_id' => '<m@x>', 'group' => null, 'article' => null]];
        $this->mock->append(new Response(200, [], '{"headers":"","body":"hi"}'));
        $res = $this->get('/m/5/body', self::HTMX);

        self::assertStringNotContainsString('hx-swap-oob', $res->body);
        self::assertSame('/messages/%3Cm%40x%3E/body', $this->history[0]['request']->getUri()->getPath());
    }

    public function testBodyWithoutHtmxIsFullPage(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>')];
        $this->store->locators = [5 => ['message_id' => '<m@x>', 'group' => 'mock.big', 'article' => '1']];
        $this->mock->append(new Response(200, [], '{"headers":"","body":"hi"}'));
        $res = $this->get('/m/5/body');

        self::assertSame(200, $res->status);
        self::assertStringContainsString('<html', $res->body);
        self::assertStringContainsString('action="/m/5/star"', $res->body);
    }

    public function testBodyNotCachedIs404AndNotMarked(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>')];
        $this->store->locators = [5 => ['message_id' => '<m@x>', 'group' => 'mock.big', 'article' => '1']];
        $this->mock->append(new Response(404, [], '{"error":"not_cached","message":"x"}'));
        $res = $this->get('/m/5/body', self::HTMX);

        self::assertSame(404, $res->status);
        self::assertStringContainsString('not been downloaded', $res->body);
        self::assertSame([], $this->store->marked);
    }

    public function testBodyBackendDownIs502(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>')];
        $this->store->locators = [5 => ['message_id' => '<m@x>', 'group' => 'mock.big', 'article' => '1']];
        $this->mock->append(new Response(500, [], 'boom'));
        $res = $this->get('/m/5/body', self::HTMX);

        self::assertSame(502, $res->status);
        self::assertStringContainsString('Could not reach the backend', $res->body);
    }

    public function testPhantomBodyIs404WithoutBackendCall(): void
    {
        $this->store->messages = [1 => FakeStore::msg(1, '<p@x>', null, ['is_phantom' => true])];
        $res = $this->get('/m/1/body', self::HTMX);

        self::assertSame(404, $res->status);
        self::assertSame([], $this->history);
    }

    public function testUnknownMessageIs404Fragment(): void
    {
        $res = $this->get('/m/42/body', self::HTMX);
        self::assertSame(404, $res->status);
        self::assertStringContainsString('<p class="error">404', $res->body);
        self::assertStringNotContainsString('<html', $res->body);
    }

    // --- star ---------------------------------------------------------------

    public function testStarWithoutHtmxRedirects(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>')];
        $res = $this->get('/m/5/star', [], 'POST', ['return' => '/g/mock.big/flat?before=10']);

        self::assertSame(303, $res->status);
        self::assertSame('/g/mock.big/flat?before=10', $res->headers['Location']);
        self::assertTrue($this->store->messages[5]['starred']);
    }

    public function testStarWithHtmxReturnsButton(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>', null, ['starred' => true])];
        $res = $this->get('/m/5/star', self::HTMX + ['sec-fetch-site' => 'same-origin'], 'POST', ['return' => '/t/1']);

        self::assertSame(200, $res->status);
        self::assertStringContainsString('aria-pressed="false"', $res->body);
        self::assertStringContainsString('name="return" value="/t/1"', $res->body);
    }

    public function testCrossSiteStarIsRefused(): void
    {
        $this->store->messages = [5 => FakeStore::msg(5, '<m@x>')];
        $res = $this->get('/m/5/star', ['sec-fetch-site' => 'cross-site'], 'POST');

        self::assertSame(403, $res->status);
        self::assertFalse($this->store->messages[5]['starred']);
    }

    public function testStarOnPhantomIs404(): void
    {
        $this->store->messages = [1 => FakeStore::msg(1, '<p@x>', null, ['is_phantom' => true])];
        self::assertSame(404, $this->get('/m/1/star', [], 'POST')->status);
    }

    public function testSafeReturn(): void
    {
        self::assertSame('/g/a?b=c', App::safeReturn('/g/a?b=c'));
        self::assertSame('/', App::safeReturn(null));
        self::assertSame('/', App::safeReturn('https://evil.example/'));
        self::assertSame('/', App::safeReturn('//evil.example/'));
        self::assertSame('/', App::safeReturn('/\\evil.example/'));
        self::assertSame('/', App::safeReturn("/x\r\nSet-Cookie: a=b"));
    }

    private static function statusLine(string $html): string
    {
        self::assertSame(1, preg_match('#<p class="status" id="status">(.*?)</p>#s', $html, $m));
        return $m[1];
    }
}
