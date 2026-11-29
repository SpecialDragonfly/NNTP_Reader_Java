<?php

declare(strict_types=1);

namespace Reader;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use PDOException;
use RuntimeException;
use Twig\Environment;

use function FastRoute\simpleDispatcher;

/**
 * Routes a request to a handler (technical-spec §6). Pages work without JavaScript; with htmx,
 * bodies load in place and the star button swaps itself.
 */
final class App
{
    public const THREADS_PER_PAGE = 50;
    public const ARTICLES_PER_PAGE = 100;

    public function __construct(
        private readonly Environment $twig,
        private readonly StatusChecker $status,
        private readonly ReaderStore $store,
        private readonly BackendClient $backend,
    ) {
    }

    public function handle(Request $req): Response
    {
        $dispatcher = simpleDispatcher(static function (RouteCollector $r): void {
            $r->addRoute('GET', '/', 'home');
            $r->addRoute('GET', '/g/{name}', 'threads');
            $r->addRoute('GET', '/g/{name}/flat', 'flat');
            $r->addRoute('GET', '/t/{root:\d{1,19}}', 'thread');
            $r->addRoute('GET', '/m/{pk:\d{1,19}}/body', 'body');
            $r->addRoute('POST', '/m/{pk:\d{1,19}}/star', 'star');
        });
        // Match on the raw path so an encoded "/" in a group name cannot split a segment, then decode.
        $route = $dispatcher->dispatch($req->method, $req->path());
        if ($route[0] === Dispatcher::METHOD_NOT_ALLOWED) {
            return $this->error($req, 405, 'Method not allowed');
        }
        if ($route[0] !== Dispatcher::FOUND) {
            return $this->error($req, 404, 'Page not found');
        }
        $args = array_map('rawurldecode', $route[2]);
        try {
            return match ($route[1]) {
                'home' => $this->home(),
                'threads' => $this->threads($req, $args['name']),
                'flat' => $this->flat($req, $args['name']),
                'thread' => $this->thread($req, self::id($args['root'])),
                'body' => $this->body($req, self::id($args['pk'])),
                'star' => $this->star($req, self::id($args['pk'])),
            };
        } catch (PDOException | RuntimeException $e) {
            error_log('reader: ' . $e->getMessage());
            return $this->error($req, 503, 'The database is unavailable. Try again shortly.');
        }
    }

    private function home(): Response
    {
        $groups = null;
        try {
            $groups = $this->store->subscribedGroups();
        } catch (PDOException | RuntimeException $e) {
            error_log('reader: ' . $e->getMessage());
        }
        return $this->page('home.html.twig', ['status' => $this->status->check(), 'groups' => $groups]);
    }

    private function threads(Request $req, string $name): Response
    {
        $before = null;
        $raw = $req->query('before');
        if ($raw !== null && ($before = Cursor::parse($raw)) === null) {
            return $this->error($req, 400, 'Bad page cursor');
        }
        $group = $this->store->group($name);
        if ($group === null) {
            return $this->error($req, 404, 'No such group');
        }
        $page = $this->store->threads($group['id'], $before, self::THREADS_PER_PAGE);
        $next = null;
        if ($page['more'] && $page['rows'] !== []) {
            $last = $page['rows'][array_key_last($page['rows'])];
            $next = (string) Cursor::after($last['last_posted_at'], $last['root']);
        }
        return $this->page('group.html.twig', [
            'group' => $group, 'threads' => $page['rows'], 'next' => $next, 'first' => $before === null,
        ]);
    }

    private function flat(Request $req, string $name): Response
    {
        $before = $req->query('before');
        if ($before !== null && preg_match('/^\d{1,20}$/D', $before) !== 1) {
            return $this->error($req, 400, 'Bad article number');
        }
        $group = $this->store->group($name);
        if ($group === null) {
            return $this->error($req, 404, 'No such group');
        }
        $page = $this->store->flat($group['id'], $before, self::ARTICLES_PER_PAGE);
        $next = $page['more'] && $page['rows'] !== [] ? $page['rows'][array_key_last($page['rows'])]['article'] : null;
        return $this->page('flat.html.twig', [
            'group' => $group, 'messages' => $page['rows'], 'next' => $next, 'first' => $before === null,
            'here' => $req->uri,
        ]);
    }

    private function thread(Request $req, ?int $root): Response
    {
        $group = null;
        $g = $req->query('g');
        if ($g !== null && $g !== '' && ($group = $this->store->group($g)) === null) {
            return $this->error($req, 404, 'No such group');
        }
        $messages = $root === null ? [] : $this->store->thread($root, $group['id'] ?? null);
        if ($messages === []) {
            return $this->error($req, 404, 'No such thread');
        }
        $tree = ThreadTree::build($messages, $root);
        $subject = null;
        foreach ($tree as $node) {
            if (!$node['msg']['is_phantom']) {
                $subject = $node['msg']['subject'];
                break;
            }
        }
        return $this->page('thread.html.twig', [
            'group' => $group, 'tree' => $tree, 'subject' => $subject, 'here' => $req->uri,
        ]);
    }

    private function body(Request $req, ?int $pk): Response
    {
        $m = $pk === null ? null : $this->store->message($pk);
        if ($m === null) {
            return $this->error($req, 404, 'No such message');
        }
        $loc = $m['is_phantom'] ? null : $this->store->locator($pk);
        $result = $loc === null ? ['status' => BackendClient::UNKNOWN] : $this->backend->body($loc);
        $markedRead = false;
        if ($result['status'] === BackendClient::OK) {
            $this->store->markRead($pk);
            $markedRead = !$m['read'];
            $m['read'] = true;
        }
        $code = match ($result['status']) {
            BackendClient::OK => 200,
            BackendClient::NOT_CACHED, BackendClient::UNKNOWN => 404,
            default => 502,
        };
        $vars = [
            'm' => $m,
            'result' => $result,
            'body_html' => $result['status'] === BackendClient::OK ? BodyRenderer::render($result['body']) : '',
            'marked_read' => $markedRead,
            'here' => $req->uri,
        ];
        return $this->page($req->isHtmx() ? 'body_fragment.html.twig' : 'message.html.twig', $vars, $code);
    }

    private function star(Request $req, ?int $pk): Response
    {
        // A form post from another site must not change state (no session, so no CSRF token to check).
        if (in_array($req->header('Sec-Fetch-Site'), ['cross-site', 'same-site'], true)) {
            return $this->error($req, 403, 'Cross-site request refused');
        }
        $starred = $pk === null ? null : $this->store->toggleStar($pk);
        if ($starred === null) {
            return $this->error($req, 404, 'No such message');
        }
        $return = self::safeReturn($req->post['return'] ?? null);
        if (!$req->isHtmx()) {
            return Response::redirect($return);
        }
        return $this->page('star.html.twig', ['m' => ['pk' => $pk, 'starred' => $starred], 'here' => $return]);
    }

    /** Only a local path: "/x" but not "//host" or "/\host". */
    public static function safeReturn(?string $r): string
    {
        if ($r === null || !str_starts_with($r, '/') || str_starts_with($r, '//') || str_contains($r, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $r) === 1) {
            return '/';
        }
        return $r;
    }

    private static function id(string $s): ?int
    {
        $v = filter_var($s, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $v === false ? null : $v;
    }

    /** @param array<string, mixed> $vars */
    private function page(string $template, array $vars, int $code = 200): Response
    {
        return new Response($code, $this->twig->render($template, $vars));
    }

    private function error(Request $req, int $code, string $message): Response
    {
        $template = $req->isHtmx() ? 'error_fragment.html.twig' : 'error.html.twig';
        return $this->page($template, ['code' => $code, 'message' => $message], $code);
    }
}
