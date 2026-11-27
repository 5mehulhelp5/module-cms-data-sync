<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Content;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Identifier and store views of CMS blocks by block ID, memoized
 *
 * A block identifier is unique per store view only, and the sync matches blocks by identifier and store views:
 * the descriptor of a block is its identifier and its store view codes. preload() reads many blocks with two
 * queries (blocks, store links), so that a batch of items does not run queries per block.
 */
class BlockIdentifierResolver
{
    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * Descriptor by block ID, null for a block that does not exist
     *
     * @var array<int, string|null>
     */
    private $descriptors = [];

    /**
     * Constructor
     *
     * @param ResourceConnection $resourceConnection
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        StoreManagerInterface $storeManager
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->storeManager = $storeManager;
    }

    /**
     * Read the descriptors of blocks that are not in the memo yet, with two queries
     *
     * @param int[] $blockIds
     * @return void
     * @throws NoSuchEntityException when a store view of a block does not exist
     */
    public function preload(array $blockIds): void
    {
        $missing = [];
        foreach ($blockIds as $blockId) {
            if (!array_key_exists((int)$blockId, $this->descriptors)) {
                $missing[(int)$blockId] = (int)$blockId;
            }
        }
        if (!$missing) {
            return;
        }
        $connection = $this->resourceConnection->getConnection();
        $pairs = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName('cms_block'), ['block_id', 'identifier'])
                ->where('block_id IN (?)', array_values($missing))
        );
        $links = $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName('cms_block_store'), ['block_id', 'store_id'])
                ->where('block_id IN (?)', array_values($missing))
        );
        $storeIds = [];
        foreach ($links as $link) {
            $storeIds[(int)$link['block_id']][] = (int)$link['store_id'];
        }
        foreach ($missing as $blockId) {
            $this->descriptors[$blockId] = isset($pairs[$blockId])
                ? $pairs[$blockId] . '|' . $this->getStoreCodes($storeIds[$blockId] ?? [])
                : null;
        }
    }

    /**
     * Forget the memo
     *
     * A caller clears it per batch: a long-lived process (the queue consumer) must not keep stale descriptors.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->descriptors = [];
    }

    /**
     * Get the descriptor of a block: its identifier and its sorted store view codes, as "identifier|code1,code2"
     *
     * @param int $blockId
     * @return string|null null when the block does not exist
     * @throws NoSuchEntityException when a store view of the block does not exist
     */
    public function getDescriptor(int $blockId): ?string
    {
        $this->preload([$blockId]);

        return $this->descriptors[$blockId];
    }

    /**
     * Get the sorted store view codes of store view IDs, comma separated
     *
     * @param int[] $storeIds
     * @return string
     * @throws NoSuchEntityException
     */
    private function getStoreCodes(array $storeIds): string
    {
        $codes = [];
        foreach ($storeIds as $storeId) {
            $codes[] = (string)$this->storeManager->getStore($storeId)->getCode();
        }
        $codes = array_values(array_unique($codes));
        sort($codes);

        return implode(',', $codes);
    }
}
