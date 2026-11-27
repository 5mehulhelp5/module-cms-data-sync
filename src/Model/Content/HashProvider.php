<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Content;

use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

/**
 * Content hashes of CMS items by ID, read in batches
 */
class HashProvider
{
    /**
     * Number of items read per query, to bound the IN lists
     */
    private const CHUNK_SIZE = 500;

    /**
     * @var SnapshotReader
     */
    private $snapshotReader;

    /**
     * @var SyncHash
     */
    private $syncHash;

    /**
     * @var BlockIdentifierResolver
     */
    private $blockIdentifierResolver;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param SnapshotReader $snapshotReader
     * @param SyncHash $syncHash
     * @param BlockIdentifierResolver $blockIdentifierResolver
     * @param LoggerInterface $logger
     */
    public function __construct(
        SnapshotReader $snapshotReader,
        SyncHash $syncHash,
        BlockIdentifierResolver $blockIdentifierResolver,
        LoggerInterface $logger
    ) {
        $this->snapshotReader = $snapshotReader;
        $this->syncHash = $syncHash;
        $this->blockIdentifierResolver = $blockIdentifierResolver;
        $this->logger = $logger;
    }

    /**
     * Get the content hashes of CMS items
     *
     * The memos of the hash are cleared first: they live for one call, so a long-lived process never keeps
     * stale values. An error on one item (unknown store view, invalid UTF-8) gives null and is logged; so does a
     * failure to read a chunk of items (null for the whole chunk, logged once). Nothing is thrown for them.
     *
     * @param string $type Page, Block or Widget
     * @param int[] $ids
     * @return array<int,string|null> hash by ID, in the order of the IDs without duplicates; null for an item
     *     that does not exist or cannot be hashed
     */
    public function getHashes(string $type, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $this->syncHash->clear();
        $hashes = array_fill_keys($ids, null);

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            try {
                $snapshots = $this->snapshotReader->readMany($type, $chunk);
                $this->blockIdentifierResolver->preload($this->getBlockIds($type, $snapshots));
            } catch (\Exception $exception) {
                // The hashes of the chunk stay null: the items are synced, as without the hash
                $this->logger->error('CMS sync hash: items cannot be read.', [
                    'type' => $type,
                    'ids' => count($chunk),
                    'exception' => $exception->getMessage(),
                ]);
                continue;
            }
            foreach ($snapshots as $id => $snapshot) {
                try {
                    $hashes[(int)$id] = $this->syncHash->calculate($type, $snapshot);
                } catch (\Throwable $exception) {
                    $this->logError($type, (int)$id, $exception);
                }
            }
        }

        return $hashes;
    }

    /**
     * Get the IDs of the blocks that the snapshots refer to
     *
     * An item whose blocks cannot be listed is left out and logged.
     *
     * @param string $type
     * @param array<int,array<string,mixed>> $snapshots
     * @return int[]
     */
    private function getBlockIds(string $type, array $snapshots): array
    {
        $blockIds = [];
        foreach ($snapshots as $id => $snapshot) {
            try {
                $itemBlockIds = $this->syncHash->getBlockIds($type, $snapshot);
            } catch (\Throwable $exception) {
                // The item is hashed without its blocks preloaded: calculate() fails and logs it again
                $this->logger->warning('CMS sync hash: blocks of an item cannot be listed.', [
                    'type' => $type,
                    'id' => (int)$id,
                    'exception' => $exception->getMessage(),
                ]);
                continue;
            }
            foreach ($itemBlockIds as $blockId) {
                $blockIds[] = $blockId;
            }
        }

        return $blockIds;
    }

    /**
     * Log the failure to hash an item
     *
     * @param string $type
     * @param int $id
     * @param \Throwable $exception
     * @return void
     */
    private function logError(string $type, int $id, \Throwable $exception): void
    {
        $this->logger->error('CMS sync hash: item cannot be hashed.', [
            'type' => $type,
            'id' => $id,
            'exception' => $exception->getMessage(),
        ]);
    }
}
