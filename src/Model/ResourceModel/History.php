<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Sync history table: the versions of the CMS items before a pull, a received push or a restore
 */
class History extends AbstractDb
{
    public const TABLE_NAME = 'sutunam_cms_sync_history';

    public const HISTORY_ID = 'history_id';
    public const ENTITY_TYPE = 'entity_type';
    public const ENTITY_ID = 'entity_id';
    public const IDENTIFIER = 'identifier';
    public const ACTION = 'action';
    public const SOURCE = 'source';
    public const REQUESTED_BY = 'requested_by';
    public const SNAPSHOT = 'snapshot';
    public const CREATED_AT = 'created_at';

    /**
     * Initialize the main table and its ID field
     *
     * @return void
     */
    protected function _construct()
    {
        $this->_init(self::TABLE_NAME, self::HISTORY_ID);
    }

    /**
     * Add a version
     *
     * @param array<string,mixed> $entry entity_type, entity_id, identifier, action, source, requested_by, snapshot
     * @return void
     */
    public function addEntry(array $entry): void
    {
        $this->getConnection()->insert($this->getMainTable(), $entry);
    }

    /**
     * Get the versions of a CMS item, newest first
     *
     * @param string $entityType
     * @param int $entityId
     * @return array<int, array<string, mixed>>
     */
    public function getEntries(string $entityType, int $entityId): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where(self::ENTITY_TYPE . ' = ?', $entityType)
            ->where(self::ENTITY_ID . ' = ?', $entityId)
            ->order(self::HISTORY_ID . ' DESC');

        return $connection->fetchAll($select);
    }

    /**
     * Get the number of versions of a CMS item
     *
     * @param string $entityType
     * @param int $entityId
     * @return int
     */
    public function countEntries(string $entityType, int $entityId): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['count' => new \Zend_Db_Expr('COUNT(*)')])
            ->where(self::ENTITY_TYPE . ' = ?', $entityType)
            ->where(self::ENTITY_ID . ' = ?', $entityId);

        return (int)$connection->fetchOne($select);
    }

    /**
     * Get one version, null when it does not exist
     *
     * @param int $historyId
     * @return array<string, mixed>|null
     */
    public function getEntry(int $historyId): ?array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where(self::HISTORY_ID . ' = ?', $historyId);
        $row = $connection->fetchRow($select);

        return is_array($row) && $row ? $row : null;
    }

    /**
     * Delete the oldest versions of a CMS item, to keep the given number of versions
     *
     * @param string $entityType
     * @param int $entityId
     * @param int $limit
     * @return int Number of deleted versions
     */
    public function prune(string $entityType, int $entityId, int $limit): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), [self::HISTORY_ID])
            ->where(self::ENTITY_TYPE . ' = ?', $entityType)
            ->where(self::ENTITY_ID . ' = ?', $entityId)
            ->order(self::HISTORY_ID . ' DESC');
        $toDelete = array_slice($connection->fetchCol($select), max(0, $limit));
        if (!$toDelete) {
            return 0;
        }

        return $connection->delete(
            $this->getMainTable(),
            [self::HISTORY_ID . ' IN (?)' => array_map('intval', $toDelete)]
        );
    }

    /**
     * Delete the versions of a CMS item (the item is deleted)
     *
     * @param string $entityType
     * @param int $entityId
     * @return int Number of deleted versions
     */
    public function deleteEntries(string $entityType, int $entityId): int
    {
        return $this->getConnection()->delete(
            $this->getMainTable(),
            [self::ENTITY_TYPE . ' = ?' => $entityType, self::ENTITY_ID . ' = ?' => $entityId]
        );
    }

    /**
     * Delete the oldest versions of every CMS item beyond the given number of versions, all of them for 0
     *
     * @param int $limit
     * @return int Number of deleted versions
     */
    public function pruneAll(int $limit): int
    {
        $connection = $this->getConnection();
        if ($limit < 1) {
            return $connection->delete($this->getMainTable());
        }

        $select = $connection->select()
            ->from($this->getMainTable(), [self::ENTITY_TYPE, self::ENTITY_ID])
            ->group([self::ENTITY_TYPE, self::ENTITY_ID]);
        $select->having('COUNT(*) > ?', $limit);
        $deleted = 0;
        foreach ($connection->fetchAll($select) as $item) {
            $deleted += $this->prune((string)$item[self::ENTITY_TYPE], (int)$item[self::ENTITY_ID], $limit);
        }

        return $deleted;
    }
}
