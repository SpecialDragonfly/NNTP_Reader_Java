<?php

declare(strict_types=1);

namespace Reader;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Twig\Environment;

use function FastRoute\simpleDispatcher;

/** Routes a request to a handler and returns [status, html]. */
final class App
{
    public function __construct(
        private readonly Environment $twig,
        private readonly StatusChecker $status,
    ) {
    }

    /** @return array{int, string} */
    public function handle(string $method, string $uri): array
    {
        $dispatcher = simpleDispatcher(static function (RouteCollector $r): void {
            $r->addRoute('GET', '/', 'home');
        });
        $path = rawurldecode(parse_url($uri, PHP_URL_PATH) ?: '/');
        $route = $dispatcher->dispatch($method, $path);

        return match ($route[0]) {
            Dispatcher::FOUND => match ($route[1]) {
                'home' => [200, $this->twig->render('home.html.twig', ['status' => $this->status->check()])],
            },
            Dispatcher::METHOD_NOT_ALLOWED => $this->error(405, 'Method not allowed'),
            default => $this->error(404, 'Page not found'),
        };
    }

    /** @return array{int, string} */
    private function error(int $code, string $message): array
    {
        return [$code, $this->twig->render('error.html.twig', ['code' => $code, 'message' => $message])];
    }
}
