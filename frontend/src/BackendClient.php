<?php

declare(strict_types=1);

namespace Reader;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Fetches article bodies from the backend (technical-spec §5.8). Group names, article numbers and
 * message-ids are path-encoded as opaque strings.
 */
final class BackendClient
{
    public const OK = 'ok';
    public const NOT_CACHED = 'not_cached';
    public const UNKNOWN = 'unknown_article';
    public const UNREACHABLE = 'unreachable';

    public function __construct(private readonly ClientInterface $http, private readonly string $baseUrl)
    {
    }

    /**
     * @param array{message_id:string, group:?string, article:?string} $loc
     * @return array{status:string, headers?:string, body?:string, detail?:string}
     */
    public function body(array $loc): array
    {
        $base = rtrim($this->baseUrl, '/');
        $url = $loc['group'] !== null && $loc['article'] !== null
            ? $base . '/groups/' . rawurlencode($loc['group']) . '/articles/' . rawurlencode($loc['article']) . '/body'
            : $base . '/messages/' . rawurlencode($loc['message_id']) . '/body';
        try {
            $res = $this->http->request('GET', $url, [
                'http_errors' => false,
                'timeout' => 5,
                'connect_timeout' => 2,
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            return ['status' => self::UNREACHABLE, 'detail' => $e->getMessage()];
        }
        $json = json_decode((string) $res->getBody(), true);
        $code = $res->getStatusCode();
        if ($code === 200 && is_array($json) && is_string($json['body'] ?? null)) {
            return [
                'status' => self::OK,
                'headers' => is_string($json['headers'] ?? null) ? $json['headers'] : '',
                'body' => $json['body'],
            ];
        }
        if ($code === 404 && is_array($json) && ($json['error'] ?? null) === 'not_cached') {
            return ['status' => self::NOT_CACHED];
        }
        if ($code === 404 && is_array($json) && in_array($json['error'] ?? null, ['unknown_article', 'unknown_group'], true)) {
            return ['status' => self::UNKNOWN];
        }
        return ['status' => self::UNREACHABLE, 'detail' => 'Backend returned HTTP ' . $code];
    }
}
