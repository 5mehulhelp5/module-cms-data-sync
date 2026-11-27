<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Content;

use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

/**
 * Tells whether a CMS item has the same content on both hosts, to skip it during the bulk syncs
 */
class ChangeDetector
{
    /**
     * @var Config
     */
    private $config;

    /**
     * @var HashProvider
     */
    private $hashProvider;

    /**
     * @var SnapshotReader
     */
    private $snapshotReader;

    /**
     * Constructor
     *
     * @param Config $config
     * @param HashProvider $hashProvider
     * @param SnapshotReader $snapshotReader
     */
    public function __construct(Config $config, HashProvider $hashProvider, SnapshotReader $snapshotReader)
    {
        $this->config = $config;
        $this->hashProvider = $hashProvider;
        $this->snapshotReader = $snapshotReader;
    }

    /**
     * Check whether the unchanged items are skipped
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->config->isSkipUnchanged();
    }

    /**
     * Check whether the remote items that a sync of the local item would change already have its content
     *
     * A remote item with the local hash has the store views of the local item, since the store codes are part of
     * the hash. A push changes every remote item of the identifier whose store views overlap them (widget
     * instances can overlap): the item is unchanged only when all of these have the local hash too. A remote item
     * whose store views are unknown is taken as overlapping.
     *
     * @param string|null $localHash
     * @param array $remoteItems Remote list items of the identifier, the hash is under the key "sync_hash"
     * @return bool
     */
    public function isUnchanged(?string $localHash, array $remoteItems): bool
    {
        if (!$this->isEnabled() || $localHash === null || $localHash === '') {
            return false;
        }

        $matchedStoreCodes = false;
        foreach ($remoteItems as $remoteItem) {
            if (is_array($remoteItem) && $this->getRemoteHash($remoteItem) === $localHash) {
                $matchedStoreCodes = $this->getStoreCodes($remoteItem);
                break;
            }
        }
        if ($matchedStoreCodes === false) {
            return false;
        }

        foreach ($remoteItems as $remoteItem) {
            if (!is_array($remoteItem) || $this->getRemoteHash($remoteItem) === $localHash) {
                continue;
            }
            $storeCodes = $this->getStoreCodes($remoteItem);
            if ($matchedStoreCodes === null || $storeCodes === null
                || array_intersect($matchedStoreCodes, $storeCodes)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the local content hashes of items, nothing is computed when the unchanged items are not skipped
     *
     * @param string $type
     * @param int[] $ids
     * @return array<int, string|null> Hash by item ID, null when it cannot be computed
     */
    public function getLocalHashes(string $type, array $ids): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        return $this->hashProvider->getHashes($type, $ids);
    }

    /**
     * Get the identifiers of local items, read in one batch
     *
     * @param string $type
     * @param int[] $ids
     * @return array<int, string> Identifier by item ID; items that do not exist or have no identifier are absent
     */
    public function getLocalIdentifiers(string $type, array $ids): array
    {
        return $this->snapshotReader->readIdentifiers($type, $ids);
    }

    /**
     * Get the content hash of a remote list item
     *
     * @param array $remoteItem
     * @return string|null null when the remote host gives none (older version)
     */
    private function getRemoteHash(array $remoteItem): ?string
    {
        $hash = $remoteItem['sync_hash'] ?? null;

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * Get the store codes of a remote list item
     *
     * Pages and blocks give them under "store_code", widget instances under "store_codes".
     *
     * @param array $remoteItem
     * @return string[]|null null when the remote item gives none
     */
    private function getStoreCodes(array $remoteItem): ?array
    {
        $codes = $remoteItem['store_code'] ?? $remoteItem['store_codes'] ?? null;
        if (is_string($codes)) {
            $codes = explode(',', $codes);
        }
        if (!is_array($codes)) {
            return null;
        }
        $codes = array_values(array_filter(array_map('strval', $codes), static function (string $code): bool {
            return $code !== '';
        }));

        return $codes ?: null;
    }
}
