<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\History;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

#[AllowMockObjectsWithoutExpectations]
class SnapshotReaderTest extends TestCase
{
    /**
     * @var AdapterInterface&MockObject
     */
    private $connection;

    /**
     * @var SnapshotReader
     */
    private $reader;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $this->reader = new SnapshotReader($resource);
    }

    public function testReadManyUsesFixedNumberOfQueries(): void
    {
        $ids = range(1, 100);
        $rows = [];
        $links = [];
        foreach ($ids as $id) {
            $rows[] = ['block_id' => (string)$id, 'identifier' => 'b' . $id];
            $links[] = ['block_id' => (string)$id, 'store_id' => '0'];
        }
        $this->connection->expects($this->exactly(2))->method('fetchAll')
            ->willReturnOnConsecutiveCalls($rows, $links);
        $this->connection->expects($this->never())->method('fetchRow');
        $this->connection->expects($this->never())->method('fetchCol');

        $snapshots = $this->reader->readMany('Block', $ids);

        $this->assertCount(100, $snapshots);
        $this->assertSame([0], $snapshots[42][SnapshotReader::STORE_IDS]);
    }

    public function testReadManyGroupsStoreIdsAndPageGroupsById(): void
    {
        $this->connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['page_id' => '2', 'identifier' => 'two'],
                ['page_id' => '1', 'identifier' => 'one'],
            ],
            [
                ['page_id' => '1', 'store_id' => '3'],
                ['page_id' => '2', 'store_id' => '1'],
                ['page_id' => '1', 'store_id' => '2'],
            ]
        );

        $snapshots = $this->reader->readMany('Page', [1, 2, 3]);

        $this->assertEqualsCanonicalizing([1, 2], array_keys($snapshots));
        $this->assertSame([2, 3], $snapshots[1][SnapshotReader::STORE_IDS]);
        $this->assertSame([1], $snapshots[2][SnapshotReader::STORE_IDS]);
        $this->assertArrayNotHasKey(3, $snapshots);
    }

    public function testReadManyGroupsWidgetPageGroups(): void
    {
        $this->connection->expects($this->exactly(2))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['instance_id' => '5', 'title' => 'a'],
                ['instance_id' => '6', 'title' => 'b'],
            ],
            [
                ['instance_id' => '5', 'page_group' => 'all_pages'],
                ['instance_id' => '6', 'page_group' => 'pages'],
                ['instance_id' => '5', 'page_group' => 'anchor_categories'],
            ]
        );

        $snapshots = $this->reader->readMany('Widget', [5, 6]);

        $this->assertArrayNotHasKey(SnapshotReader::STORE_IDS, $snapshots[5]);
        $this->assertSame(
            [['page_group' => 'all_pages'], ['page_group' => 'anchor_categories']],
            $snapshots[5][SnapshotReader::PAGE_GROUPS]
        );
        $this->assertSame([['page_group' => 'pages']], $snapshots[6][SnapshotReader::PAGE_GROUPS]);
    }

    public function testReadManyWithoutIdsOrUnknownTypeRunsNoQuery(): void
    {
        $this->connection->expects($this->never())->method('fetchAll');

        $this->assertSame([], $this->reader->readMany('Block', []));
        $this->assertSame([], $this->reader->readMany('Block', [0, -1]));
        $this->assertSame([], $this->reader->readMany('Unknown', [1]));
    }

    /**
     * The identifiers are read with one query on the identifier column, without the content
     *
     * @return void
     */
    public function testReadIdentifiersReadsOnlyTheIdentifierColumn(): void
    {
        $this->connection->expects($this->never())->method('fetchAll');
        $this->connection->expects($this->once())->method('fetchPairs')
            ->willReturn(['1' => 'home', '2' => '', '3' => null, '4' => 'about']);

        $this->assertSame([1 => 'home', 4 => 'about'], $this->reader->readIdentifiers('Page', [1, 2, 3, 4, 4]));
    }

    /**
     * Nothing is read without IDs or for an unknown type
     *
     * @return void
     */
    public function testReadIdentifiersWithoutIdsOrUnknownTypeRunsNoQuery(): void
    {
        $this->connection->expects($this->never())->method('fetchPairs');

        $this->assertSame([], $this->reader->readIdentifiers('Page', [0]));
        $this->assertSame([], $this->reader->readIdentifiers('Unknown', [1]));
    }

    public function testReadManyWithNoRowSkipsLinkQuery(): void
    {
        $this->connection->expects($this->once())->method('fetchAll')->willReturn([]);

        $this->assertSame([], $this->reader->readMany('Block', [1]));
    }

    public function testReadSameAsReadMany(): void
    {
        $this->connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['block_id' => '7', 'identifier' => 'seven']],
            [['block_id' => '7', 'store_id' => '2'], ['block_id' => '7', 'store_id' => '0']]
        );

        $this->assertSame(
            [
                SnapshotReader::FIELDS => ['identifier' => 'seven'],
                SnapshotReader::STORE_IDS => [0, 2],
            ],
            $this->reader->read('Block', 7)
        );
    }

    public function testReadMissingItemIsNull(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);

        $this->assertNull($this->reader->read('Block', 7));
        $this->assertNull($this->reader->read('Block', 0));
        $this->assertNull($this->reader->read('Unknown', 7));
    }

    public function testReadIgnoresIdAndTimestamps(): void
    {
        $this->connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [[
                'block_id' => '7',
                'identifier' => 'seven',
                'creation_time' => '2026-01-01',
                'update_time' => '2026-01-02',
            ]],
            []
        );

        $snapshot = $this->reader->read('Block', 7);

        $this->assertSame(['identifier' => 'seven'], $snapshot[SnapshotReader::FIELDS]);
        $this->assertSame([], $snapshot[SnapshotReader::STORE_IDS]);
    }
}
