<?php

declare(strict_types=1);

namespace Reader\Tests;

use MockData;
use PDO;
use PHPUnit\Framework\TestCase;
use Reader\Cursor;
use Reader\PdoStore;

/** Runs against a real MySQL with the V1 schema (CI only); skipped when DB_HOST is unset. */
final class PdoStoreIT extends TestCase
{
    private static ?PDO $pdo = null;
    private PdoStore $store;

    public static function setUpBeforeClass(): void
    {
        if (getenv('DB_HOST') === false || getenv('DB_HOST') === '') {
            return;
        }
        if (!defined('MOCK_DATA_NO_MAIN')) {
            define('MOCK_DATA_NO_MAIN', true);
        }
        require_once __DIR__ . '/../../dev/mock-data/mock.php';
        self::$pdo = MockData::connectFromEnv();
        MockData::generate(self::$pdo);
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            self::markTestSkipped('DB_HOST is not set');
        }
        $pdo = self::$pdo;
        $this->store = new PdoStore(static fn (): PDO => $pdo);
    }

    private function gid(string $name): int
    {
        $g = $this->store->group($name);
        self::assertNotNull($g);
        return $g['id'];
    }

    public function testGroups(): void
    {
        $names = array_column($this->store->subscribedGroups(), 'name');
        self::assertContains('mock.big', $names);
        self::assertContains('mock.misc', $names);
        self::assertNull($this->store->group('mock.nope'));
    }

    public function testFlatPagingAboveUint32(): void
    {
        $gid = $this->gid('mock.big');
        $first = $this->store->flat($gid, null, 50);
        self::assertCount(50, $first['rows']);
        self::assertTrue($first['more']);
        $top = $first['rows'][0]['article'];
        self::assertIsString($top);
        self::assertGreaterThan(4294967295, (int) $top);

        $last = end($first['rows'])['article'];
        $second = $this->store->flat($gid, $last, 50);
        self::assertSame((string) ((int) $last - 1), $second['rows'][0]['article']);
    }

    public function testThreadPagingVisitsEveryThreadOnce(): void
    {
        $gid = $this->gid('mock.big');
        $seen = [];
        $cursor = null;
        for ($i = 0; $i < 1000; $i++) {
            $page = $this->store->threads($gid, $cursor, 100);
            foreach ($page['rows'] as $r) {
                self::assertArrayNotHasKey($r['root'], $seen);
                self::assertNotNull($r['subject'], 'phantom roots get a real subject');
                $seen[$r['root']] = true;
            }
            if (!$page['more']) {
                break;
            }
            $last = end($page['rows']);
            $cursor = Cursor::after($last['last_posted_at'], $last['root']);
        }
        $total = (int) self::$pdo->query("SELECT COUNT(*) FROM thread_groups WHERE group_id = $gid")->fetchColumn();
        self::assertCount($total, $seen);
    }

    public function testThreadReadAndStar(): void
    {
        $gid = $this->gid('mock.big');
        $root = $this->store->threads($gid, null, 1)['rows'][0]['root'];
        $msgs = $this->store->thread($root, $gid);
        self::assertNotEmpty($msgs);
        $real = array_values(array_filter($msgs, static fn (array $m): bool => !$m['is_phantom']))[0];

        $loc = $this->store->locator($real['pk']);
        self::assertSame($real['message_id'], $loc['message_id']);

        $this->store->markRead($real['pk']);
        $this->store->markRead($real['pk']);
        self::assertTrue($this->store->message($real['pk'])['read']);

        self::assertTrue($this->store->toggleStar($real['pk']));
        self::assertFalse($this->store->toggleStar($real['pk']));
        self::assertNull($this->store->toggleStar(PHP_INT_MAX));
    }

    public function testPhantomsCannotBeReadOrStarred(): void
    {
        $pk = self::$pdo->query("SELECT id FROM messages WHERE is_phantom AND message_id LIKE '%@mock.invalid>' LIMIT 1")->fetchColumn();
        if ($pk === false) {
            self::markTestSkipped('mock data has no phantom');
        }
        $pk = (int) $pk;
        self::assertNull($this->store->locator($pk));
        self::assertNull($this->store->toggleStar($pk));
        $this->store->markRead($pk);
        self::assertFalse($this->store->message($pk)['read']);
    }
}
