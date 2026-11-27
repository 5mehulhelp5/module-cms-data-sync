<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\History;

use Magento\Framework\App\ResourceConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\CmsTables;

/**
 * Read the stored data of a CMS page, block or widget instance, as saved in the database
 *
 * Every column of the main table is read (columns added by other modules too), except its ID and dates,
 * with the store views of the item, and the page groups of a widget instance.
 */
class SnapshotReader
{
    public const FIELDS = 'fields';
    public const STORE_IDS = 'store_ids';
    public const PAGE_GROUPS = 'page_groups';

    /**
     * Columns that change on every save, or that cannot be restored
     */
    private const IGNORED_COLUMNS = ['creation_time', 'update_time'];

    /**
     * Columns of a widget instance page group, without its IDs: a restore creates the page groups again
     */
    private const PAGE_GROUP_COLUMNS = [
        'page_group',
        'layout_handle',
        'block_reference',
        'page_for',
        'entities',
        'page_template',
    ];

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * Constructor
     *
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        ResourceConnection $resourceConnection
    ) {
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Check whether the CMS type has a history
     *
     * @param string $type
     * @return bool
     */
    public function isSupported(string $type): bool
    {
        return isset(CmsTables::MAP[$type]);
    }

    /**
     * Read a CMS item, null when the type is unknown or the item does not exist
     *
     * @param string $type Block, Page or Widget
     * @param int $id
     * @return array<string, mixed>|null fields: the columns, store_ids: int[], page_groups (widget): the rows
     */
    public function read(string $type, int $id): ?array
    {
        return $this->readMany($type, [$id])[$id] ?? null;
    }

    /**
     * Read the identifiers of several CMS items, with one query on the identifier column only
     *
     * @param string $type Block, Page or Widget
     * @param int[] $ids
     * @return array<int,string> identifier by ID; items that do not exist, have no identifier, and unsupported
     *     types are absent
     */
    public function readIdentifiers(string $type, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if (!$ids || !$this->isSupported($type)) {
            return [];
        }
        [$table, $idField] = CmsTables::MAP[$type];
        $connection = $this->resourceConnection->getConnection();
        $pairs = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName($table), [$idField, 'identifier'])
                ->where($idField . ' IN (?)', $ids)
        );

        $identifiers = [];
        foreach ($pairs as $id => $identifier) {
            if (is_string($identifier) && $identifier !== '') {
                $identifiers[(int)$id] = $identifier;
            }
        }

        return $identifiers;
    }

    /**
     * Read several CMS items with a fixed number of queries
     *
     * One query for the rows, one for the store views (pages and blocks), one for the page groups (widgets),
     * whatever the number of IDs. The caller bounds the number of IDs (an IN list).
     *
     * @param string $type Block, Page or Widget
     * @param int[] $ids
     * @return array<int,array<string,mixed>> snapshots by ID, as read() gives them; items that do not exist and
     *     unsupported types are absent
     */
    public function readMany(string $type, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if (!$ids || !$this->isSupported($type)) {
            return [];
        }
        [$table, $idField, $storeTable] = CmsTables::MAP[$type];
        $connection = $this->resourceConnection->getConnection();

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName($table))
                ->where($idField . ' IN (?)', $ids)
        );
        $snapshots = [];
        foreach ($rows as $row) {
            $id = (int)($row[$idField] ?? 0);
            unset($row[$idField]);
            foreach (self::IGNORED_COLUMNS as $column) {
                unset($row[$column]);
            }
            $snapshots[$id] = [self::FIELDS => $row];
        }
        if (!$snapshots) {
            return [];
        }
        $foundIds = array_keys($snapshots);

        if ($storeTable !== null) {
            $storeIds = array_fill_keys($foundIds, []);
            $links = $connection->fetchAll(
                $connection->select()
                    ->from($this->resourceConnection->getTableName($storeTable), [$idField, 'store_id'])
                    ->where($idField . ' IN (?)', $foundIds)
            );
            foreach ($links as $link) {
                $storeIds[(int)$link[$idField]][] = (int)$link['store_id'];
            }
            foreach ($storeIds as $snapshotId => $linkedStoreIds) {
                sort($linkedStoreIds);
                $snapshots[$snapshotId][self::STORE_IDS] = $linkedStoreIds;
            }
        }

        if ($type === ApiHelper::CMS_TYPE_WIDGET) {
            $pageGroups = array_fill_keys($foundIds, []);
            $groups = $connection->fetchAll(
                $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName('widget_instance_page'),
                        array_merge(['instance_id'], self::PAGE_GROUP_COLUMNS)
                    )
                    ->where('instance_id IN (?)', $foundIds)
                    ->order('page_id ASC')
            );
            foreach ($groups as $group) {
                $instanceId = (int)$group['instance_id'];
                unset($group['instance_id']);
                $pageGroups[$instanceId][] = $group;
            }
            foreach ($pageGroups as $snapshotId => $groupRows) {
                $snapshots[$snapshotId][self::PAGE_GROUPS] = $groupRows;
            }
        }

        return $snapshots;
    }
}
