<?php

declare(strict_types=1);

namespace Reader\Tests;

use PHPUnit\Framework\TestCase;
use Reader\ThreadTree;

final class ThreadTreeTest extends TestCase
{
    /** @param list<array<string, mixed>> $msgs @return list<string> */
    private static function shape(array $msgs, int $root): array
    {
        return array_map(static fn (array $n): string => $n['msg']['message_id'] . '@' . $n['depth'], ThreadTree::build($msgs, $root));
    }

    public function testNestsRepliesUnderParents(): void
    {
        $msgs = [
            FakeStore::msg(1, '<r>'),
            FakeStore::msg(2, '<a>', '<r>'),
            FakeStore::msg(3, '<b>', '<r>'),
            FakeStore::msg(4, '<a1>', '<a>'),
        ];
        self::assertSame(['<r>@0', '<a>@1', '<a1>@2', '<b>@1'], self::shape($msgs, 1));
    }

    public function testOrphansAttachToRoot(): void
    {
        $msgs = [FakeStore::msg(1, '<r>'), FakeStore::msg(2, '<x>', '<missing>')];
        self::assertSame(['<r>@0', '<x>@1'], self::shape($msgs, 1));
    }

    public function testDepthIsCapped(): void
    {
        $msgs = [FakeStore::msg(1, '<m1>')];
        for ($i = 2; $i <= 9; $i++) {
            $msgs[] = FakeStore::msg($i, "<m$i>", '<m' . ($i - 1) . '>');
        }
        $depths = array_column(ThreadTree::build($msgs, 1), 'depth');
        self::assertSame([0, 1, 2, 3, 4, 5, 5, 5, 5], $depths);
    }

    public function testSurvivesReferenceLoops(): void
    {
        $msgs = [
            FakeStore::msg(1, '<r>'),
            FakeStore::msg(2, '<a>', '<b>'),
            FakeStore::msg(3, '<b>', '<a>'),
            FakeStore::msg(4, '<self>', '<self>'),
        ];
        $out = self::shape($msgs, 1);
        self::assertCount(4, $out);
        self::assertSame('<r>@0', $out[0]);
        self::assertContains('<self>@1', $out);
        self::assertContains('<a>@1', $out);
    }

    public function testMissingRootStillShowsEverything(): void
    {
        $msgs = [FakeStore::msg(2, '<a>', '<gone>'), FakeStore::msg(3, '<b>', '<a>')];
        self::assertSame(['<a>@0', '<b>@1'], self::shape($msgs, 1));
    }
}
