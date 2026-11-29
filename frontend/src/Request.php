<?php

declare(strict_types=1);

namespace Reader;

/** The parts of an HTTP request the app looks at. Header names are lower-case. */
final readonly class Request
{
    /**
     * @param array<string, string> $headers
     * @param array<string, string> $post
     */
    public function __construct(
        public string $method,
        public string $uri,
        public array $headers = [],
        public array $post = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (is_string($v) && str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        $post = array_filter($_POST, 'is_string');
        return new self($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', $headers, $post);
    }

    public function path(): string
    {
        $p = parse_url($this->uri, PHP_URL_PATH);
        return is_string($p) && $p !== '' ? $p : '/';
    }

    public function query(string $name): ?string
    {
        parse_str((string) parse_url($this->uri, PHP_URL_QUERY), $q);
        $v = $q[$name] ?? null;
        return is_string($v) ? $v : null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isHtmx(): bool
    {
        return $this->header('HX-Request') === 'true';
    }
}
