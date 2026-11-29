<?php

declare(strict_types=1);

namespace Reader;

/**
 * Orders a thread's messages as a tree (depth-first, children oldest first).
 * Parents are matched by message-id. A message whose parent is missing from the thread hangs off the root,
 * so nothing is lost when an ancestor was never seen. Depth is capped for display.
 */
final class ThreadTree
{
    public const MAX_DEPTH = 5;

    /**
     * @param list<array<string, mixed>> $messages rows with pk, message_id and parent_msg_id, oldest first
     * @return list<array{msg: array<string, mixed>, depth: int}>
     */
    public static function build(array $messages, int $rootPk): array
    {
        $root = null;
        $byId = [];
        foreach ($messages as $m) {
            if ($m['pk'] === $rootPk) {
                $root = $m;
            }
            $byId[$m['message_id']] = true;
        }
        $children = [];
        $top = [];
        foreach ($messages as $m) {
            if ($root !== null && $m['pk'] === $rootPk) {
                continue;
            }
            $parent = $m['parent_msg_id'];
            if ($parent !== null && $parent !== $m['message_id'] && isset($byId[$parent])) {
                $children[$parent][] = $m;
            } elseif ($root !== null) {
                $children[$root['message_id']][] = $m;
            } else {
                $top[] = $m;
            }
        }

        $out = [];
        $seen = [];
        $walk = static function (array $m, int $depth) use (&$walk, &$out, &$seen, $children): void {
            if (isset($seen[$m['pk']])) {
                return; // a reference loop in bad data
            }
            $seen[$m['pk']] = true;
            $out[] = ['msg' => $m, 'depth' => min($depth, self::MAX_DEPTH)];
            foreach ($children[$m['message_id']] ?? [] as $c) {
                $walk($c, $depth + 1);
            }
        };
        foreach ($root !== null ? [$root] : $top as $m) {
            $walk($m, 0);
        }
        // Anything only reachable through a loop is still shown, at the top level.
        foreach ($messages as $m) {
            if (!isset($seen[$m['pk']])) {
                $walk($m, $root !== null ? 1 : 0);
            }
        }
        return $out;
    }
}
