<?php

declare(strict_types=1);

namespace Reader;

/**
 * Keyset cursor for the threaded group view: (last_posted_at, thread_root_id).
 * Text form is "2026-01-01T09:00:00,123", or "none,123" for threads with no date (they sort last).
 */
final readonly class Cursor
{
    private const PATTERN = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}|none),(\d{1,19})$/D';

    private function __construct(public ?string $ts, public int $root)
    {
    }

    public static function parse(string $s): ?self
    {
        if (preg_match(self::PATTERN, $s, $m) !== 1) {
            return null;
        }
        $root = filter_var($m[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($root === false) {
            return null;
        }
        if ($m[1] === 'none') {
            return new self(null, $root);
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $m[1], new \DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d\TH:i:s') !== $m[1]) {
            return null;
        }
        return new self($dt->format('Y-m-d H:i:s'), $root);
    }

    /** @param ?string $ts a DATETIME as MySQL returns it ("Y-m-d H:i:s") */
    public static function after(?string $ts, int $root): self
    {
        return new self($ts === null ? null : substr($ts, 0, 19), $root);
    }

    public function __toString(): string
    {
        return ($this->ts === null ? 'none' : str_replace(' ', 'T', $this->ts)) . ',' . $this->root;
    }
}
