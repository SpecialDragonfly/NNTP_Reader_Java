<?php

declare(strict_types=1);

namespace Reader;

use Closure;
use PDO;

/**
 * ReaderStore on MySQL. The connection is opened on first use, so pages that never touch the
 * database (and the status line) still render when it is down.
 * Article numbers are BIGINT UNSIGNED: they are selected as CHAR and bound as strings with CAST.
 */
final class PdoStore implements ReaderStore
{
    private const MESSAGE_COLUMNS = 'm.id AS pk, m.message_id, m.subject, m.from_name, m.posted_at, m.parent_msg_id, '
        . 'm.is_phantom, (rs.message_pk IS NOT NULL) AS is_read, COALESCE(rs.starred, FALSE) AS starred';

    private ?PDO $pdo = null;

    /** @param Closure(): PDO $connect */
    public function __construct(private readonly Closure $connect)
    {
    }

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    public function subscribedGroups(): array
    {
        $rows = $this->db()->query('SELECT id, name, description FROM newsgroups WHERE subscribed = TRUE ORDER BY name')
            ->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::groupRow(...), $rows);
    }

    public function group(string $name): ?array
    {
        $st = $this->db()->prepare('SELECT id, name, description FROM newsgroups WHERE name = ?');
        $st->execute([$name]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::groupRow($row);
    }

    public function threads(int $groupId, ?Cursor $before, int $limit): array
    {
        // NULL last_posted_at sorts last under DESC, so the order is (dated threads newest first, then undated).
        $where = 'tg.group_id = ?';
        $args = [$groupId];
        if ($before !== null && $before->ts !== null) {
            $where .= ' AND (tg.last_posted_at < ? OR (tg.last_posted_at = ? AND tg.thread_root_id < ?)'
                . ' OR tg.last_posted_at IS NULL)';
            array_push($args, $before->ts, $before->ts, $before->root);
        } elseif ($before !== null) {
            $where .= ' AND tg.last_posted_at IS NULL AND tg.thread_root_id < ?';
            $args[] = $before->root;
        }
        // A phantom root has no subject or author: show the thread's earliest real message instead.
        $sql = 'SELECT tg.thread_root_id AS root, tg.message_count AS count, tg.last_posted_at, '
            . 'COALESCE(m.subject, f.subject) AS subject, COALESCE(m.from_name, f.from_name) AS from_name '
            . 'FROM thread_groups tg JOIN messages m ON m.id = tg.thread_root_id '
            . 'LEFT JOIN messages f ON m.is_phantom AND f.id = (SELECT m2.id FROM messages m2 '
            . 'WHERE m2.thread_root_id = tg.thread_root_id AND NOT m2.is_phantom '
            . 'ORDER BY m2.posted_at IS NULL, m2.posted_at, m2.id LIMIT 1) '
            . "WHERE $where ORDER BY tg.last_posted_at DESC, tg.thread_root_id DESC LIMIT " . ($limit + 1);
        $st = $this->db()->prepare($sql);
        $st->execute($args);
        $rows = array_map(static fn (array $r): array => [
            'root' => (int) $r['root'],
            'count' => (int) $r['count'],
            'last_posted_at' => $r['last_posted_at'],
            'subject' => $r['subject'],
            'from_name' => $r['from_name'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        return self::page($rows, $limit);
    }

    public function flat(int $groupId, ?string $before, int $limit): array
    {
        $where = 'ga.group_id = ?';
        $args = [$groupId];
        if ($before !== null) {
            $where .= ' AND ga.article_number < CAST(? AS UNSIGNED)';
            $args[] = $before;
        }
        $sql = 'SELECT CAST(ga.article_number AS CHAR) AS article, ' . self::MESSAGE_COLUMNS . ' '
            . 'FROM group_articles ga JOIN messages m ON m.id = ga.message_pk '
            . 'LEFT JOIN read_state rs ON rs.message_pk = m.id '
            . "WHERE $where ORDER BY ga.article_number DESC LIMIT " . ($limit + 1);
        $st = $this->db()->prepare($sql);
        $st->execute($args);
        return self::page(array_map(self::messageRow(...), $st->fetchAll(PDO::FETCH_ASSOC)), $limit);
    }

    public function thread(int $rootPk, ?int $groupId): array
    {
        // The article number in the given group, if any (cross-posts and phantoms may have none there).
        $article = $groupId === null
            ? 'NULL'
            : '(SELECT CAST(MIN(ga.article_number) AS CHAR) FROM group_articles ga WHERE ga.message_pk = m.id AND ga.group_id = ?)';
        $sql = "SELECT $article AS article, " . self::MESSAGE_COLUMNS . ' '
            . 'FROM messages m LEFT JOIN read_state rs ON rs.message_pk = m.id '
            . 'WHERE m.thread_root_id = ? ORDER BY m.posted_at IS NULL, m.posted_at, m.id';
        $st = $this->db()->prepare($sql);
        $st->execute($groupId === null ? [$rootPk] : [$groupId, $rootPk]);
        return array_map(self::messageRow(...), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function message(int $pk): ?array
    {
        $st = $this->db()->prepare('SELECT NULL AS article, ' . self::MESSAGE_COLUMNS . ' '
            . 'FROM messages m LEFT JOIN read_state rs ON rs.message_pk = m.id WHERE m.id = ?');
        $st->execute([$pk]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::messageRow($row);
    }

    public function locator(int $pk): ?array
    {
        $st = $this->db()->prepare('SELECT m.message_id, g.name AS grp, CAST(ga.article_number AS CHAR) AS article '
            . 'FROM messages m LEFT JOIN group_articles ga ON ga.message_pk = m.id '
            . 'LEFT JOIN newsgroups g ON g.id = ga.group_id '
            . 'WHERE m.id = ? AND NOT m.is_phantom ORDER BY g.name IS NULL, g.name LIMIT 1');
        $st->execute([$pk]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return ['message_id' => $row['message_id'], 'group' => $row['grp'], 'article' => $row['article']];
    }

    public function markRead(int $pk): void
    {
        $this->db()->prepare('INSERT INTO read_state (message_pk, read_at) '
            . 'SELECT id, UTC_TIMESTAMP(3) FROM messages WHERE id = ? AND NOT is_phantom '
            . 'ON DUPLICATE KEY UPDATE message_pk = message_pk')->execute([$pk]);
    }

    public function toggleStar(int $pk): ?bool
    {
        // read_state.read_at is NOT NULL, so starring an unread message also marks it read.
        $ins = $this->db()->prepare('INSERT INTO read_state (message_pk, read_at, starred) '
            . 'SELECT id, UTC_TIMESTAMP(3), TRUE FROM messages WHERE id = ? AND NOT is_phantom '
            . 'ON DUPLICATE KEY UPDATE starred = NOT starred');
        $ins->execute([$pk]);
        if ($ins->rowCount() === 0) {
            return null;
        }
        $st = $this->db()->prepare('SELECT starred FROM read_state WHERE message_pk = ?');
        $st->execute([$pk]);
        return (bool) $st->fetchColumn();
    }

    /** @param array<string, mixed> $r */
    private static function groupRow(array $r): array
    {
        return ['id' => (int) $r['id'], 'name' => $r['name'], 'description' => $r['description']];
    }

    /** @param array<string, mixed> $r */
    private static function messageRow(array $r): array
    {
        return [
            'pk' => (int) $r['pk'],
            'message_id' => $r['message_id'],
            'subject' => $r['subject'],
            'from_name' => $r['from_name'],
            'posted_at' => $r['posted_at'],
            'parent_msg_id' => $r['parent_msg_id'],
            'is_phantom' => (bool) $r['is_phantom'],
            'read' => (bool) $r['is_read'],
            'starred' => (bool) $r['starred'],
            'article' => $r['article'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows up to $limit + 1 rows
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    private static function page(array $rows, int $limit): array
    {
        return ['rows' => array_slice($rows, 0, $limit), 'more' => count($rows) > $limit];
    }
}
