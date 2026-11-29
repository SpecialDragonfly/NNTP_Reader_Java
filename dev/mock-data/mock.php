<?php

declare(strict_types=1);

/**
 * Mock data for the Phase 2 reader UI (technical-spec §10).
 *
 * Usage, from the repo root (the script is piped in because dev/ is not in the frontend image):
 *   docker compose exec -T frontend php -- generate < dev/mock-data/mock.php
 *   docker compose exec -T frontend php -- clear    < dev/mock-data/mock.php
 *
 * Everything it writes is recognisable: groups are named mock.* and message-ids end in @mock.invalid>.
 * "generate" clears those rows first, so it can be run repeatedly. Output is deterministic (fixed seed).
 *
 * Groups:
 *   mock.big  5,000 messages; article numbers 4294965000-4294969999 (straddling 2^32 = 4294967296); threads up to 6 levels deep.
 *   mock.misc edge cases: a phantom thread root, non-ASCII and HTML-looking subjects, a <script> body,
 *             a very long line, nested quotes, an uncached body, sparse article numbers.
 *   mock.chat a few small threads and one message cross-posted with mock.misc.
 */
final class MockData
{
    public const DOMAIN = '@mock.invalid>';
    public const BIG_FIRST_ARTICLE = 4294965000;
    public const BIG_COUNT = 5000;
    public const MAX_DEPTH = 5; // root is depth 0, so 6 levels

    private const NAMES = [
        ['Ada Lovelace', 'ada@example.org'], ['Grace Hopper', 'grace@example.net'],
        ['Linus Example', 'linus@example.com'], ['Margaret H.', 'mh@example.org'],
        ['Ken T', 'ken@example.net'], ['Dennis R', 'dmr@example.com'],
        ['Barbara L', 'barbara@example.org'], ['Alan T', 'alan@example.net'],
        ['Frances A', 'fran@example.com'], ['Edsger D', 'ewd@example.org'],
        ['Radia P', 'radia@example.net'], ['Donald K', 'dek@example.com'],
    ];
    private const TOPICS = [
        'tin', 'slrn', 'INN', 'leafnode', 'killfiles', 'threading', 'Usenet etiquette', 'quoting style',
        'binary groups', 'NNTP over TLS', 'overview databases', 'article expiry', 'cross-posting',
        'moderated groups', 'signature length', 'UTF-8 headers', 'Message-ID generation', 'spam filters',
    ];
    private const OPENERS = [
        'Question about', 'Thoughts on', 'Problem with', 'Anyone using', 'Best practice for',
        'Help needed:', 'Announcement:', 'Long-term experience with', 'Why I stopped using', 'FAQ:',
    ];
    private const WORDS = [
        'server', 'client', 'group', 'thread', 'header', 'reply', 'config', 'spool', 'feed', 'peer',
        'article', 'archive', 'reader', 'newsrc', 'filter', 'score', 'batch', 'range', 'window', 'cache',
        'works', 'fails', 'seems', 'probably', 'actually', 'really', 'quite', 'mostly', 'never', 'always',
        'the', 'a', 'my', 'your', 'this', 'that', 'with', 'without', 'after', 'before', 'because', 'and',
    ];

    /** @var array<string, array<string, mixed>> keyed by message-id, in creation order */
    private array $msgs = [];

    private function __construct()
    {
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $cmd = $argv[1] ?? '';
        if (!in_array($cmd, ['generate', 'clear'], true)) {
            fwrite(STDERR, "usage: php mock.php generate|clear\n");
            return 2;
        }
        try {
            $pdo = self::connectFromEnv();
            if ($cmd === 'clear') {
                $pdo->beginTransaction();
                self::clear($pdo);
                $pdo->commit();
                echo "Mock data cleared.\n";
            } else {
                $s = self::generate($pdo);
                printf("Mock data generated: %d groups, %d messages, %d bodies, %d threads.\n",
                    $s['groups'], $s['messages'], $s['bodies'], $s['threads']);
            }
            return 0;
        } catch (Throwable $e) {
            fwrite(STDERR, 'mock-data failed: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    public static function connectFromEnv(): PDO
    {
        $env = static fn (string $k, string $d = ''): string => (string) (getenv($k) ?: $d);
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $env('DB_HOST', 'db'), $env('DB_PORT', '3306'), $env('DB_NAME'));
        $pdo = new PDO($dsn, $env('DB_USER'), $env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    /** Removes every mock row. Runs inside the caller's transaction, if any. */
    public static function clear(PDO $pdo): void
    {
        $byMsg = "JOIN messages m ON m.id = t.message_pk WHERE m.message_id LIKE '%@mock.invalid>'";
        $byGroup = "JOIN newsgroups g ON g.id = t.group_id WHERE g.name LIKE 'mock.%'";
        $pdo->exec("DELETE t FROM read_state t $byMsg");
        $pdo->exec("DELETE t FROM message_bodies t $byMsg");
        $pdo->exec("DELETE t FROM thread_groups t $byGroup");
        $pdo->exec("DELETE t FROM group_articles t $byGroup");
        $pdo->exec("DELETE t FROM group_articles t $byMsg");
        $pdo->exec("DELETE t FROM sync_ranges t $byGroup");
        $pdo->exec("DELETE FROM messages WHERE message_id LIKE '%@mock.invalid>'");
        $pdo->exec("DELETE FROM newsgroups WHERE name LIKE 'mock.%'");
    }

    /**
     * Clears, then writes all mock data in one transaction.
     * @return array{groups:int, messages:int, bodies:int, threads:int}
     */
    public static function generate(PDO $pdo): array
    {
        mt_srand(42);
        $m = new self();
        $m->build();
        $pdo->beginTransaction();
        try {
            self::clear($pdo);
            $stats = $m->write($pdo);
            $pdo->commit();
            return $stats;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---- building the in-memory model -------------------------------------------------------

    private function build(): void
    {
        $base = gmmktime(9, 0, 0, 1, 1, 2026);

        // mock.big: random threads until 5,000 messages; the first thread is a forced 6-deep chain.
        $n = 0;
        $t = 0;
        while ($n < self::BIG_COUNT) {
            $size = $t === 0 ? 8 : min(self::BIG_COUNT - $n, self::threadSize());
            $start = $base + mt_rand(0, 270 * 86400);
            $n += $this->randomThread(['mock.big'], 'big', $n, $this->rootSubject(), $size, $start, $t === 0);
            $t++;
        }

        // mock.misc
        $miscStart = $base + 200 * 86400;
        $this->add('<lost.1' . self::DOMAIN, null, 0, ['mock.misc'], subject: null, phantom: true);
        $r1 = $this->add('<misc.lost-a' . self::DOMAIN, '<lost.1' . self::DOMAIN, $miscStart, ['mock.misc'],
            subject: 'Re: The thread whose root expired',
            body: "The first article of this thread is no longer on the server.\nThe reader should still group the replies together.\n");
        $this->add('<misc.lost-b' . self::DOMAIN, $r1, $miscStart + 3600, ['mock.misc'],
            body: "Agreed. It should show something like \"(message not available)\" for the root.\n");
        $this->add('<misc.lost-c' . self::DOMAIN, '<lost.1' . self::DOMAIN, $miscStart + 7200, ['mock.misc'],
            subject: 'Re: The thread whose root expired',
            body: "A second direct reply to the missing root.\n");

        $this->add('<misc.utf8' . self::DOMAIN, null, $miscStart + 86400, ['mock.misc'],
            subject: 'Café — naïve résumé ✓ 日本語',
            body: "Non-ASCII in the subject and body: Ünïcödé, “smart quotes”, emoji 🎉, and 日本語のテキスト.\n");
        $this->add('<misc.html' . self::DOMAIN, null, $miscStart + 2 * 86400, ['mock.misc'],
            subject: '<b>Not bold</b> & <i>not italic</i>',
            body: "This body must show as text, not run:\n<script>alert('xss')</script>\n<img src=x onerror=alert(1)>\n"
                . "<a href=\"javascript:alert(1)\">click</a>\nAmpersands & angle brackets < > stay visible.\n");
        $this->add('<misc.long' . self::DOMAIN, null, $miscStart + 3 * 86400, ['mock.misc'],
            subject: 'A very long line',
            body: 'This line keeps going. ' . str_repeat('word ', 120) . "end.\n"
                . 'No spaces at all: ' . str_repeat('x', 400) . "\n"
                . 'A long URL: https://example.com/' . str_repeat('segment/', 40) . "?q=1&r=2\n");
        $q = $this->add('<misc.quote' . self::DOMAIN, null, $miscStart + 4 * 86400, ['mock.misc'],
            subject: 'Quote depth test',
            body: "Plain text.\n> One level\n> > Two levels, spaced\n>>> Three levels\n>>>> Four levels\n>>>>>> Six levels (shown as four)\nBack to plain.\nLinks: https://example.com/page?x=1&y=2, and (http://example.org/a_b).\n");
        $this->add('<misc.quote-re' . self::DOMAIN, $q, $miscStart + 4 * 86400 + 600, ['mock.misc']);
        $this->add('<misc.uncached' . self::DOMAIN, null, $miscStart + 5 * 86400, ['mock.misc'],
            subject: 'This body is not cached', body: null);
        $this->add('<misc.cross' . self::DOMAIN, null, $miscStart + 6 * 86400, ['mock.misc', 'mock.chat'],
            subject: 'Cross-posted to mock.misc and mock.chat',
            body: "This article appears in both groups with different article numbers.\n");

        // mock.chat
        for ($i = 0; $i < 4; $i++) {
            $this->randomThread(['mock.chat'], "chat$i", 0, $this->rootSubject(), mt_rand(2, 6),
                $base + 250 * 86400 + $i * 86400, false);
        }
    }

    private static function threadSize(): int
    {
        $r = mt_rand(1, 100);
        return match (true) {
            $r <= 30 => 1,
            $r <= 60 => mt_rand(2, 4),
            $r <= 90 => mt_rand(5, 12),
            default => mt_rand(13, 30),
        };
    }

    /** @param list<string> $groups */
    private function randomThread(array $groups, string $prefix, int $offset, string $subject, int $size,
                                  int $start, bool $chain): int
    {
        $root = $this->add("<$prefix." . ($offset + 1) . self::DOMAIN, null, $start, $groups, subject: $subject);
        $nodes = [$root];
        for ($i = 1; $i < $size; $i++) {
            if ($chain) {
                $parent = $nodes[min($i - 1, count($nodes) - 1)];
                if ($this->msgs[$parent]['depth'] >= self::MAX_DEPTH) {
                    $parent = $root;
                }
            } else {
                $candidates = array_values(array_filter($nodes, fn ($id) => $this->msgs[$id]['depth'] < self::MAX_DEPTH));
                $parent = $candidates[mt_rand(0, count($candidates) - 1)];
            }
            $ts = $this->msgs[$parent]['ts'] + mt_rand(300, 86400);
            $nodes[] = $this->add("<$prefix." . ($offset + $i + 1) . self::DOMAIN, $parent, $ts, $groups);
        }
        return $size;
    }

    private function rootSubject(): string
    {
        return self::OPENERS[mt_rand(0, count(self::OPENERS) - 1)] . ' ' . self::TOPICS[mt_rand(0, count(self::TOPICS) - 1)];
    }

    /**
     * Adds a message. An empty subject becomes "Re: " + the root's. The body defaults to a generated one
     * that quotes the parent; body: null leaves the message uncached.
     * @param list<string> $groups
     */
    private function add(string $mid, ?string $parent, int $ts, array $groups, ?string $subject = '',
                         string|null|false $body = false, bool $phantom = false): string
    {
        $p = $parent === null ? null : $this->msgs[$parent];
        if ($subject === '' && $p !== null) {
            $rootSubject = $this->msgs[$p['root']]['subject'] ?? $p['subject'] ?? '';
            $subject = 'Re: ' . preg_replace('/^(Re:\s*)+/i', '', (string) $rootSubject);
        }
        [$name, $email] = self::NAMES[mt_rand(0, count(self::NAMES) - 1)];
        if ($body === false && !$phantom) {
            $body = $this->generateBody($p, $name);
        }
        $this->msgs[$mid] = [
            'mid' => $mid,
            'parent' => $parent,
            'refs' => $p === null ? [] : [...$p['refs'], $parent],
            'root' => $p === null ? $mid : $p['root'],
            'depth' => $p === null ? 0 : $p['depth'] + 1,
            'ts' => $phantom ? null : $ts,
            'subject' => $phantom ? null : $subject,
            'name' => $name,
            'email' => $email,
            'groups' => $phantom ? [] : $groups,
            'body' => $phantom ? null : $body,
            'phantom' => $phantom,
        ];
        return $mid;
    }

    /** @param array<string, mixed>|null $parent */
    private function generateBody(?array $parent, string $author): string
    {
        $out = '';
        if ($parent !== null && $parent['body'] !== null) {
            $out .= $parent['name'] . " wrote:\n";
            $lines = array_slice(explode("\n", rtrim((string) $parent['body'], "\n")), 0, 8);
            foreach ($lines as $l) {
                $out .= ($l === '' ? '>' : (str_starts_with($l, '>') ? '>' : '> ')) . $l . "\n";
            }
            $out .= "\n";
        }
        for ($i = 0, $n = mt_rand(1, 4); $i < $n; $i++) {
            $out .= $this->sentence() . "\n";
        }
        if (mt_rand(1, 6) === 1) {
            $out .= "See https://example.com/page?x=" . mt_rand(1, 99) . "&y=2 for details.\n";
        }
        return $out . "\n-- \n" . $author . "\n";
    }

    private function sentence(): string
    {
        $w = [];
        for ($i = 0, $n = mt_rand(5, 14); $i < $n; $i++) {
            $w[] = self::WORDS[mt_rand(0, count(self::WORDS) - 1)];
        }
        return ucfirst(implode(' ', $w)) . '.';
    }

    // ---- writing -------------------------------------------------------------------------------

    /** @return array{groups:int, messages:int, bodies:int, threads:int} */
    private function write(PDO $pdo): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $groupIds = [];
        $insGroup = $pdo->prepare('INSERT INTO newsgroups (name, description, posting_status, subscribed, seeded_at, '
            . 'server_low, server_high, server_count, high_water, last_synced_at) VALUES (?, ?, \'y\', TRUE, ?, 0, 0, 0, 0, ?)');
        foreach (['mock.big' => 'Mock data: 5,000 messages', 'mock.misc' => 'Mock data: edge cases',
                     'mock.chat' => 'Mock data: small group'] as $name => $desc) {
            $insGroup->execute([$name, $desc, $now, $now]);
            $groupIds[$name] = (int) $pdo->lastInsertId();
        }

        $insMsg = $pdo->prepare('INSERT INTO messages (message_id, subject, subject_raw, from_name, from_email, from_raw, '
            . 'posted_at, date_raw, bytes, line_count, references_raw, parent_msg_id, thread_root_id, is_phantom, threaded) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, TRUE)');
        $insBody = $pdo->prepare('INSERT INTO message_bodies (message_pk, headers_raw, body, fetched_at) VALUES (?, ?, ?, ?)');
        $insArt = $pdo->prepare('INSERT INTO group_articles (group_id, article_number, message_pk) VALUES (?, ?, ?)');
        $setRoot = $pdo->prepare('UPDATE messages SET thread_root_id = ? WHERE id = ?');

        // Phantoms first (they have no time), then real messages in posting order.
        $all = array_values($this->msgs);
        usort($all, static fn ($a, $b) => [$a['ts'] ?? -1, $a['mid']] <=> [$b['ts'] ?? -1, $b['mid']]);

        $pks = [];
        $next = ['mock.big' => self::BIG_FIRST_ARTICLE, 'mock.misc' => 3, 'mock.chat' => 100];
        $range = [];
        $threads = [];
        $bodies = 0;
        foreach ($all as $m) {
            $date = $m['ts'] === null ? null : gmdate('Y-m-d H:i:s', $m['ts']);
            $dateRaw = $m['ts'] === null ? null : gmdate('D, d M Y H:i:s +0000', $m['ts']);
            $from = $m['phantom'] ? null : sprintf('%s <%s>', $m['name'], $m['email']);
            $refs = $m['refs'] === [] ? null : implode(' ', $m['refs']);
            $body = $m['body'];
            $insMsg->execute([
                $m['mid'], $m['subject'], $m['subject'], $m['phantom'] ? null : $m['name'],
                $m['phantom'] ? null : $m['email'], $from, $date, $dateRaw,
                $body === null ? null : strlen($body), $body === null ? null : substr_count($body, "\n"),
                $refs, $m['parent'], $m['root'] === $m['mid'] ? null : $pks[$m['root']], $m['phantom'] ? 1 : 0,
            ]);
            $pk = (int) $pdo->lastInsertId();
            $pks[$m['mid']] = $pk;
            if ($m['root'] === $m['mid']) {
                $setRoot->execute([$pk, $pk]);
            }
            if ($body !== null) {
                $headers = "From: $from\nNewsgroups: " . implode(',', $m['groups']) . "\nSubject: {$m['subject']}\n"
                    . "Date: $dateRaw\nMessage-ID: {$m['mid']}\n" . ($refs === null ? '' : "References: $refs\n");
                $insBody->execute([$pk, $headers, $body, $now . '.000']);
                $bodies++;
            }
            foreach ($m['groups'] as $g) {
                $num = $next[$g];
                $next[$g] += $g === 'mock.big' ? 1 : mt_rand(1, 3); // small groups have gaps, as real ones do
                $insArt->execute([$groupIds[$g], $num, $pk]);
                $range[$g] ??= [$num, $num, 0];
                $range[$g][1] = $num;
                $range[$g][2]++;
                $key = $g . "\0" . $m['root'];
                $threads[$key] = [$groupIds[$g], $m['root'], ($threads[$key][2] ?? 0) + 1, $date, $pk];
            }
        }

        $insThread = $pdo->prepare('INSERT INTO thread_groups (group_id, thread_root_id, message_count, last_posted_at, '
            . 'last_message_pk) VALUES (?, ?, ?, ?, ?)');
        foreach ($threads as [$gid, $root, $count, $last, $lastPk]) {
            $insThread->execute([$gid, $pks[$root], $count, $last, $lastPk]);
        }
        $upd = $pdo->prepare('UPDATE newsgroups SET server_low = ?, server_high = ?, server_count = ?, high_water = ? WHERE id = ?');
        foreach ($range as $g => [$low, $high, $count]) {
            $upd->execute([$low, $high, $count, $high, $groupIds[$g]]);
        }

        // Some read and starred state so the list styling is visible straight away.
        $insRead = $pdo->prepare('INSERT INTO read_state (message_pk, read_at, starred) VALUES (?, ?, ?)');
        foreach ($all as $m) {
            if (!$m['phantom'] && str_starts_with($m['mid'], '<big.') && mt_rand(1, 10) <= 3) {
                $insRead->execute([$pks[$m['mid']], $now . '.000', mt_rand(1, 15) === 1 ? 1 : 0]);
            }
        }

        return ['groups' => count($groupIds), 'messages' => count($all), 'bodies' => $bodies, 'threads' => count($threads)];
    }
}

if (PHP_SAPI === 'cli' && !defined('MOCK_DATA_NO_MAIN')) {
    exit(MockData::main($argv));
}
