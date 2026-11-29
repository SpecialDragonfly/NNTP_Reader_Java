<?php

declare(strict_types=1);

namespace Reader;

/**
 * Read access to the reader's tables, plus read/star state (technical-spec §7.2).
 * Article numbers are returned as decimal strings and never converted to int.
 * Message rows are arrays with keys: pk, message_id, subject, from_name, posted_at (?string, UTC),
 * parent_msg_id, is_phantom (bool), read (bool), starred (bool), and article (?string) where a group is known.
 */
interface ReaderStore
{
    /** @return list<array{id:int, name:string, description:?string}> */
    public function subscribedGroups(): array;

    /** @return array{id:int, name:string, description:?string}|null */
    public function group(string $name): ?array;

    /**
     * Threads by last activity, newest first, strictly after the cursor (null = first page).
     * Each row: root (int), count (int), last_posted_at (?string), subject (?string), from_name (?string).
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    public function threads(int $groupId, ?Cursor $before, int $limit): array;

    /**
     * Messages by article number, highest first, below $before (a decimal string, null = first page).
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    public function flat(int $groupId, ?string $before, int $limit): array;

    /**
     * Every message in the thread with this root, oldest first. Empty if the root is unknown.
     * @return list<array<string, mixed>>
     */
    public function thread(int $rootPk, ?int $groupId): array;

    /** @return array<string, mixed>|null one message row, or null if unknown */
    public function message(int $pk): ?array;

    /**
     * Where to fetch a body: the first group/article pair the message has, plus its message-id.
     * @return array{message_id:string, group:?string, article:?string}|null
     */
    public function locator(int $pk): ?array;

    public function markRead(int $pk): void;

    /** Flips the star and returns the new state, or null if the message is unknown or a phantom. */
    public function toggleStar(int $pk): ?bool;
}
