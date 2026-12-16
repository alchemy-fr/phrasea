<?php

declare(strict_types=1);

namespace App\Tests\Unit\PerfDataset;

use App\PerfDataset\CollectionAccessCalculator;
use PHPUnit\Framework\TestCase;

final class CollectionAccessCalculatorTest extends TestCase
{
    private const string WORKSPACE = '11111111-0000-4000-8000-000000000000';
    private const string ROOT = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const string CHILD = 'aaaaaaaa-0000-4000-8000-000000000002';
    private const string GRANDCHILD = 'aaaaaaaa-0000-4000-8000-000000000003';
    private const string OTHER_ROOT = 'aaaaaaaa-0000-4000-8000-000000000004';

    public function testOwnersGrantsAndPaths(): void
    {
        $rows = self::compute([
            ['id' => self::ROOT, 'parent' => null, 'privacy' => 0, 'owner' => 'alice'],
            ['id' => self::CHILD, 'parent' => 0, 'privacy' => 2, 'owner' => 'bob'],
            ['id' => self::GRANDCHILD, 'parent' => 1, 'privacy' => 2, 'owner' => 'bob'],
        ], [
            ['userId' => 'group-readers', 'objectType' => 'collection', 'objectId' => self::CHILD, 'mask' => 1],
            // No VIEW bit: not a way to see the collection
            ['userId' => 'carol', 'objectType' => 'collection', 'objectId' => self::CHILD, 'mask' => 4],
            ['userId' => 'dave', 'objectType' => 'asset', 'objectId' => self::CHILD, 'mask' => 1],
        ]);

        $root = str_replace('-', 'Z', self::ROOT);
        $child = $root.'.'.str_replace('-', 'Z', self::CHILD);
        $this->assertSame([
            self::ROOT.'|alice|0|'.$root,
            self::ROOT.'|ws-owner|0|'.$root,
            self::CHILD.'|bob|2|'.$child,
            self::CHILD.'|group-readers|2|'.$child,
            // bob already has a row on the parent: none on the grandchild
        ], $rows);
    }

    public function testWorkspaceOwnersGetTheRootsOnly(): void
    {
        $rows = self::compute([
            ['id' => self::ROOT, 'parent' => null, 'privacy' => 1, 'owner' => 'alice'],
            ['id' => self::CHILD, 'parent' => 0, 'privacy' => 1, 'owner' => 'alice'],
            ['id' => self::OTHER_ROOT, 'parent' => null, 'privacy' => 3, 'owner' => 'ws-owner'],
        ], [
            ['userId' => 'group-admins', 'objectType' => 'workspace', 'objectId' => self::WORKSPACE, 'mask' => 128 | 1],
            ['userId' => 'group-editors', 'objectType' => 'workspace', 'objectId' => self::WORKSPACE, 'mask' => 1 | 4],
            ['userId' => 'group-elsewhere', 'objectType' => 'workspace', 'objectId' => 'another-workspace', 'mask' => 128],
        ]);

        $this->assertSame([
            self::ROOT.'|alice|1|'.str_replace('-', 'Z', self::ROOT),
            self::ROOT.'|group-admins|1|'.str_replace('-', 'Z', self::ROOT),
            self::ROOT.'|ws-owner|1|'.str_replace('-', 'Z', self::ROOT),
            self::OTHER_ROOT.'|ws-owner|3|'.str_replace('-', 'Z', self::OTHER_ROOT),
            self::OTHER_ROOT.'|group-admins|3|'.str_replace('-', 'Z', self::OTHER_ROOT),
        ], $rows);
    }

    public function testEveryoneRowIsKeptOnEachLevelAndRaisedToThePublicPrivacy(): void
    {
        $rows = self::compute([
            ['id' => self::ROOT, 'parent' => null, 'privacy' => 0, 'owner' => 'alice'],
            ['id' => self::CHILD, 'parent' => 0, 'privacy' => 5, 'owner' => 'alice'],
        ], [
            ['userId' => null, 'objectType' => 'collection', 'objectId' => self::ROOT, 'mask' => 1],
            ['userId' => null, 'objectType' => 'collection', 'objectId' => self::CHILD, 'mask' => 1],
        ], null);

        $root = str_replace('-', 'Z', self::ROOT);
        $this->assertSame([
            self::ROOT.'|alice|0|'.$root,
            self::ROOT.'||4|'.$root,
            self::CHILD.'||5|'.$root.'.'.str_replace('-', 'Z', self::CHILD),
        ], $rows);
    }

    /**
     * @param list<array<string, mixed>> $collections
     * @param list<array<string, mixed>> $aces
     *
     * @return list<string>
     */
    private static function compute(array $collections, array $aces, ?string $workspaceOwner = 'ws-owner'): array
    {
        return array_map(
            static fn (array $row): string => implode('|', [$row['collectionId'], $row['userId'], $row['privacy'], $row['path']]),
            CollectionAccessCalculator::compute($collections, self::WORKSPACE, $workspaceOwner, $aces),
        );
    }
}
