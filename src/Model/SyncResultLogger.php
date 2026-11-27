<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;

/**
 * Classify the result of a synced CMS item and log each failed item on one line in var/log/cms-sync.log
 *
 * A failure to read the item labels of a log line is logged and never stops the sync itself.
 */
class SyncResultLogger
{
    public const STATUS_SYNCED = 'synced';
    public const STATUS_WARNING = 'warning';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_FAILED = 'failed';

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var string
     */
    private $requestedBy = '';

    /**
     * @var array<int, string>|null store id => code
     */
    private $storeCodes;

    /**
     * Constructor
     *
     * @param ResourceConnection $resourceConnection
     * @param LoggerInterface $logger
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        LoggerInterface $logger
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->logger = $logger;
    }

    /**
     * Set the admin user logged with the next failures
     *
     * @param string $requestedBy
     * @return void
     */
    public function setRequestedBy(string $requestedBy): void
    {
        $this->requestedBy = $requestedBy;
    }

    /**
     * Get the admin user name of the current sync, empty when unknown
     *
     * @return string
     */
    public function getRequestedBy(): string
    {
        return $this->requestedBy;
    }

    /**
     * Get the status matching a processor pull()/push() result
     *
     * @param array $response success, error_message, notice_message
     * @return string
     */
    public function getStatus(array $response): string
    {
        $hasError = $this->toText($response['error_message'] ?? '') !== '';
        if (!empty($response['success'])) {
            return $hasError ? self::STATUS_WARNING : self::STATUS_SYNCED;
        }
        // Not synced without an error, but with a reason: skipped on purpose (overwrite disabled...)
        if (!$hasError && $this->toText($response['notice_message'] ?? '') !== '') {
            return self::STATUS_SKIPPED;
        }

        return self::STATUS_FAILED;
    }

    /**
     * Log an item from a processor pull()/push() result when it failed or partly failed
     *
     * @param string $type
     * @param string $action
     * @param int $cmsId
     * @param array $response success, type (created), error_message, notice_message
     * @return void
     */
    public function logResult(string $type, string $action, int $cmsId, array $response): void
    {
        $status = $this->getStatus($response);
        if (!in_array($status, [self::STATUS_FAILED, self::STATUS_WARNING], true)) {
            return;
        }

        $message = $this->toText($response['error_message'] ?? '');
        if ($message === '') {
            $message = __('Unknown error')->render();
        }
        $notice = $this->toText($response['notice_message'] ?? '');
        if ($notice !== '') {
            $message .= "\n" . $notice;
        }

        $this->logItem($status, $type, $action, (string)$cmsId, $this->getLabel($type, $cmsId), $message);
    }

    /**
     * Log a remote item that could not be created locally (pull of a new remote item)
     *
     * @param string $type
     * @param string $identifier
     * @param mixed $storeCodes remote store view codes of the item
     * @param string $message
     * @return void
     */
    public function logNotCreated(string $type, string $identifier, $storeCodes, string $message): void
    {
        $this->logItem(
            self::STATUS_FAILED,
            $type,
            ApiHelper::REQUEST_SYNC_TYPE_PULL,
            'new',
            ['identifier' => $identifier, 'store_codes' => $this->normalizeStoreCodes($storeCodes)],
            $this->toText($message)
        );
    }

    /**
     * Log the items of a request that could not be processed
     *
     * @param string $type
     * @param string $action
     * @param int[] $cmsIds
     * @param string $reason
     * @return void
     */
    public function logRequestFailed(string $type, string $action, array $cmsIds, string $reason): void
    {
        if (!$cmsIds) {
            return;
        }

        $this->logger->warning(
            sprintf('Sync failed: %s %s IDs %s: %s', $action, $type, implode(',', $cmsIds), $this->toText($reason)),
            ['requested_by' => $this->requestedBy]
        );
    }

    /**
     * Log a failed (or partly failed) item on one line, so every failure is in var/log/cms-sync.log
     *
     * @param string $status
     * @param string $type
     * @param string $action
     * @param string $cmsId
     * @param array|null $label identifier, store_codes
     * @param string $message
     * @return void
     */
    private function logItem(
        string $status,
        string $type,
        string $action,
        string $cmsId,
        ?array $label,
        string $message
    ): void {
        $this->logger->warning(
            sprintf(
                'Sync %s: %s %s ID %s "%s" (%s): %s',
                $status,
                $action,
                $type,
                $cmsId,
                (string)($label['identifier'] ?? '?'),
                implode(', ', (array)($label['store_codes'] ?? [])),
                str_replace("\n", ' | ', $message)
            ),
            ['requested_by' => $this->requestedBy]
        );
    }

    /**
     * Get the identifier and store view codes of a local CMS item, null when it cannot be read
     *
     * @param string $type
     * @param int $cmsId
     * @return array{identifier: string|null, store_codes: string[]}|null
     */
    private function getLabel(string $type, int $cmsId): ?array
    {
        if ($cmsId <= 0 || !isset(CmsTables::MAP[$type])) {
            return null;
        }

        [$table, $idField, $storeTable] = CmsTables::MAP[$type];
        try {
            $connection = $this->resourceConnection->getConnection();
            $columns = ['identifier'];
            if ($storeTable === null) {
                $columns[] = 'store_ids';
            }
            $row = $connection->fetchRow(
                $connection->select()
                    ->from($this->resourceConnection->getTableName($table), $columns)
                    ->where($idField . ' = ?', $cmsId)
            );
            if (!$row) {
                return null;
            }

            $storeIds = $storeTable === null
                ? explode(',', (string)$row['store_ids'])
                : $connection->fetchCol(
                    $connection->select()
                        ->from($this->resourceConnection->getTableName($storeTable), ['store_id'])
                        ->where($idField . ' = ?', $cmsId)
                );

            return ['identifier' => $row['identifier'], 'store_codes' => $this->toStoreCodes($storeIds)];
        } catch (\Exception $e) {
            $this->logger->error(
                'Cannot read the CMS item of the sync log: ' . $e->getMessage(),
                ['type' => $type, 'id' => $cmsId, 'exception' => $e]
            );

            return null;
        }
    }

    /**
     * Convert store ids to sorted store codes ("admin" is All Store Views)
     *
     * @param array $storeIds
     * @return string[]
     */
    private function toStoreCodes(array $storeIds): array
    {
        if ($this->storeCodes === null) {
            $connection = $this->resourceConnection->getConnection();
            $this->storeCodes = array_map('strval', $connection->fetchPairs(
                $connection->select()->from($this->resourceConnection->getTableName('store'), ['store_id', 'code'])
            ));
        }

        $codes = [];
        foreach ($storeIds as $storeId) {
            if ($storeId !== '' && isset($this->storeCodes[(int)$storeId])) {
                $codes[] = $this->storeCodes[(int)$storeId];
            }
        }

        return $this->normalizeStoreCodes($codes);
    }

    /**
     * Sort and deduplicate store codes
     *
     * @param mixed $storeCodes
     * @return string[]
     */
    private function normalizeStoreCodes($storeCodes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', (array)$storeCodes))));
        sort($codes);

        return $codes;
    }

    /**
     * Convert a processor message to plain text, one message per line
     *
     * @param mixed $message
     * @return string
     */
    private function toText($message): string
    {
        $text = (string)preg_replace('/<br\s*\/?>/i', "\n", (string)$message);

        return trim(strip_tags($text));
    }
}
