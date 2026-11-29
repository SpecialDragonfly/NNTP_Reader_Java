<?php

declare(strict_types=1);

namespace Reader;

/**
 * Turns an article body (plain text) into safe HTML: everything is escaped, quoted lines get a
 * q1..q4 class by depth, and http(s) URLs become links. The body is never interpreted as HTML.
 */
final class BodyRenderer
{
    private const URL = '~https?://[^\s<>"]+~i';
    private const ESC = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

    public static function render(string $body): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $body));
        $html = [];
        foreach ($lines as $line) {
            $depth = self::quoteDepth($line);
            $inner = self::linkify($line);
            $html[] = $depth === 0 ? $inner : '<span class="q' . min($depth, 4) . '">' . $inner . '</span>';
        }
        return '<pre class="body">' . implode("\n", $html) . '</pre>';
    }

    /** Number of leading ">" markers, allowing spaces between them ("> > text" is depth 2). */
    public static function quoteDepth(string $line): int
    {
        if (preg_match('/^(?:[ \t]*>)+/', $line, $m) !== 1) {
            return 0;
        }
        return substr_count($m[0], '>');
    }

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, self::ESC, 'UTF-8');
    }

    private static function linkify(string $line): string
    {
        if (preg_match_all(self::URL, $line, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return self::escape($line);
        }
        $out = '';
        $pos = 0;
        foreach ($matches[0] as [$url, $offset]) {
            $url = self::trimUrl($url);
            $out .= self::escape(substr($line, $pos, $offset - $pos));
            $e = self::escape($url);
            $out .= '<a href="' . $e . '" rel="noopener noreferrer" target="_blank">' . $e . '</a>';
            $pos = $offset + strlen($url);
        }
        return $out . self::escape(substr($line, $pos));
    }

    /** Drops sentence punctuation after a URL, and a closing bracket that has no opening one in the URL. */
    private static function trimUrl(string $url): string
    {
        while ($url !== '') {
            $last = $url[-1];
            if (str_contains(".,;:!?'", $last)) {
                $url = substr($url, 0, -1);
            } elseif ($last === ')' && substr_count($url, '(') < substr_count($url, ')')) {
                $url = substr($url, 0, -1);
            } elseif ($last === ']' && substr_count($url, '[') < substr_count($url, ']')) {
                $url = substr($url, 0, -1);
            } else {
                break;
            }
        }
        return $url;
    }
}
