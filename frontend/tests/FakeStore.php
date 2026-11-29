<?php

declare(strict_types=1);

namespace Reader\Tests;

use Reader\Cursor;
use Reader\ReaderStore;
use RuntimeException;

/** In-memory ReaderStore for route tests. Set $down to make every call throw. */
final class FakeStore implements ReaderStore
{
    public bool $down = false;
    /** @var list<array{id:int, name:string, description:?string}> */
    public array $groups = [];
    /** @var array<int, array<string, mixed>> keyed by pk */
    public array $messages = [];
    /** @var array<int, array{message_id:string, group:?string, article:?string}> */
    public array $locators = [];
    /** @var list<array<string, mixed>> */
    public array $threadRows = [];
    public bool $more = false;
    /** @var list<int> */
    public array $marked = [];
    public ?Cursor $lastCursor = null;
    public ?string $lastBefore = null;

    private function up(): void
    {
        if ($this->down) {
            throw new RuntimeException('store down');
        }
    }

    public function subscribedGroups(): array
    {
        $this->up();
        return $this->groups;
    }

    public function group(string $name): ?array
    {
        $this->up();
        foreach ($this->groups as $g) {
            if ($g['name'] === $name) {
                return $g;
            }
        }
        return null;
    }

    public function threads(int $groupId, ?Cursor $before, int $limit): array
    {
        $this->up();
        $this->lastCursor = $before;
        return ['rows' => $this->threadRows, 'more' => $this->more];
    }

    public function flat(int $groupId, ?string $before, int $limit): array
    {
        $this->up();
        $this->lastBefore = $before;
        return ['rows' => array_values($this->messages), 'more' => $this->more];
    }

    public function thread(int $rootPk, ?int $groupId): array
    {
        $this->up();
        return isset($this->messages[$rootPk]) ? array_values($this->messages) : [];
    }

    public function message(int $pk): ?array
    {
        $this->up();
        return $this->messages[$pk] ?? null;
    }

    public function locator(int $pk): ?array
    {
        $this->up();
        return $this->locators[$pk] ?? null;
    }

    public function markRead(int $pk): void
    {
        $this->up();
        $this->marked[] = $pk;
        $this->messages[$pk]['read'] = true;
    }

    public function toggleStar(int $pk): ?bool
    {
        $this->up();
        if (!isset($this->messages[$pk]) || $this->messages[$pk]['is_phantom']) {
            return null;
        }
        return $this->messages[$pk]['starred'] = !$this->messages[$pk]['starred'];
    }

    /** @return array<string, mixed> */
    public static function msg(int $pk, string $id, ?string $parent = null, array $extra = []): array
    {
        return $extra + [
            'pk' => $pk, 'message_id' => $id, 'subject' => 'Subject ' . $pk, 'from_name' => 'Alice',
            'posted_at' => '2026-01-01 09:00:00', 'parent_msg_id' => $parent, 'is_phantom' => false,
            'read' => false, 'starred' => false, 'article' => (string) (4294967295 + $pk),
        ];
    }
}
