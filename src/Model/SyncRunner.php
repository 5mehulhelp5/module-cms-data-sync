<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model;

use Magento\Cms\Model\Page\IdentityMap as PageIdentityMap;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;

/**
 * Run a pull/push of all items or of a list of ids, and normalize the processor results
 */
class SyncRunner
{
    /**
     * @var ProcessorFactory
     */
    private $processorFactory;

    /**
     * @var ApiHelper
     */
    private $apiHelper;

    /**
     * @var ApiConnection
     */
    private $apiConnection;

    /**
     * @var DataHelper
     */
    private $dataHelper;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var PageIdentityMap
     */
    private $pageIdentityMap;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var ItemSyncer
     */
    private $itemSyncer;

    /**
     * @var ConfigHelper
     */
    private $configHelper;

    /**
     * @var ChangeDetector
     */
    private $changeDetector;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param ProcessorFactory $processorFactory
     * @param ApiHelper $apiHelper
     * @param ApiConnection $apiConnection
     * @param DataHelper $dataHelper
     * @param StoreManagerInterface $storeManager
     * @param PageIdentityMap $pageIdentityMap
     * @param SyncResultLogger $resultLogger
     * @param ItemSyncer $itemSyncer
     * @param ConfigHelper $configHelper
     * @param ChangeDetector $changeDetector
     * @param LoggerInterface $logger
     */
    public function __construct(
        ProcessorFactory $processorFactory,
        ApiHelper $apiHelper,
        ApiConnection $apiConnection,
        DataHelper $dataHelper,
        StoreManagerInterface $storeManager,
        PageIdentityMap $pageIdentityMap,
        SyncResultLogger $resultLogger,
        ItemSyncer $itemSyncer,
        ConfigHelper $configHelper,
        ChangeDetector $changeDetector,
        LoggerInterface $logger
    ) {
        $this->processorFactory = $processorFactory;
        $this->apiHelper = $apiHelper;
        $this->apiConnection = $apiConnection;
        $this->dataHelper = $dataHelper;
        $this->storeManager = $storeManager;
        $this->pageIdentityMap = $pageIdentityMap;
        $this->resultLogger = $resultLogger;
        $this->itemSyncer = $itemSyncer;
        $this->configHelper = $configHelper;
        $this->changeDetector = $changeDetector;
        $this->logger = $logger;
    }

    /**
     * Pull or push all items of a CMS type, or only the given ids
     *
     * The remote data cached by the shared helpers is dropped first, because a queue consumer
     * process handles several runs and the remote host may have changed in between.
     * The run uses the default store view, as an admin request does (the admin area does not switch to the admin
     * store): the settings of its website and its base URL, so a queued sync reads the same settings as the action
     * that queued it, and replaces the same base URL as the Sync button.
     * The pages loaded by the run are released from the CMS page identity map at the end, so a long-lived
     * consumer process does not keep them in memory.
     * Each item of the run gets one sync history version at most: the one before the run.
     * "failed_ids" lists the given ids that failed, so that a retry syncs only them; it is empty for all items.
     *
     * @param string $type
     * @param string $action
     * @param int[]|null $ids
     * @param string $requestedBy admin user logged with the failed items
     * @return array{created: int, updated: int, skipped: int, failed: int, failed_ids: int[], errors: string[],
     *     notices: string[]}
     * @throws \Exception when the run cannot start or a processor stops the whole run
     */
    public function run(string $type, string $action, ?array $ids = null, string $requestedBy = ''): array
    {
        $this->resultLogger->setRequestedBy($requestedBy);
        $this->apiHelper->resetCache();
        $this->dataHelper->resetCache();
        $this->apiConnection->resetRetryCount();

        // Switched and restored by id, as documented by StoreManagerInterface::setCurrentStore()
        $currentStoreId = (int)$this->storeManager->getStore()->getId();
        $defaultStoreView = $this->storeManager->getDefaultStoreView();
        if ($defaultStoreView !== null) {
            $this->storeManager->setCurrentStore((int)$defaultStoreView->getId());
        }
        $this->itemSyncer->beginRun();
        try {
            return $this->runProcessor($type, $action, $ids);
        } finally {
            $this->itemSyncer->endRun();
            $this->storeManager->setCurrentStore($currentStoreId);
            $this->pageIdentityMap->clear();
        }
    }

    /**
     * Call the processor and normalize its result
     *
     * @param string $type
     * @param string $action
     * @param int[]|null $ids
     * @return array{created: int, updated: int, skipped: int, failed: int, failed_ids: int[], errors: string[],
     *     notices: string[]}
     * @throws \Exception when a processor stops the whole run
     */
    private function runProcessor(string $type, string $action, ?array $ids): array
    {
        $processor = $this->processorFactory->create($type, []);

        if ($ids === null) {
            $raw = $action === ApiHelper::REQUEST_SYNC_TYPE_PULL ? $processor->pullAll() : $processor->pushAll();

            return [
                'created' => (int)($raw['total_create_success'] ?? 0),
                'updated' => (int)($raw['total_update_success'] ?? 0),
                'skipped' => (int)($raw['total_skipped'] ?? 0),
                'failed' => (int)($raw['total_failed'] ?? 0),
                'failed_ids' => [],
                'errors' => $this->splitMessages($raw['error_message'] ?? ''),
                'notices' => $this->splitMessages($raw['notice_message'] ?? ''),
            ];
        }

        $result = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'failed_ids' => [],
            'errors' => [],
            'notices' => [],
        ];
        // As "Pull All": my existing items are not overwritten when the overwrite is disabled
        $skipPull = $action === ApiHelper::REQUEST_SYNC_TYPE_PULL && !$this->configHelper->isOverwrite();
        [$unchangedIds, $identifiers] = $skipPull ? [[], []] : $this->getUnchangedIds($type, $ids);
        // Identifiers synced by the run: a push can change the remote item of another item of the run with the
        // same identifier (remote item of "All Store Views"), so the comparison made before the run is stale
        $syncedIdentifiers = [];
        foreach ($ids as $id) {
            $identifier = $identifiers[(int)$id] ?? null;
            if ($skipPull) {
                $response = $this->skipPull($type, (int)$id);
            } elseif (isset($unchangedIds[(int)$id]) && !isset($syncedIdentifiers[(string)$identifier])) {
                $response = $this->skipUnchanged($type, $action, (int)$id);
            } else {
                $response = $this->itemSyncer->sync($processor, $type, $action, $id);
                if ($identifier !== null) {
                    $syncedIdentifiers[$identifier] = true;
                }
            }

            $errorMessage = trim(strip_tags((string)$response['error_message']));
            $noticeMessage = trim(strip_tags((string)$response['notice_message']));
            // A successful item can still carry an error, e.g. one of its remote store variants failed
            if ($errorMessage !== '') {
                $result['errors'][] = __('ID %1: %2', $id, $errorMessage)->render();
            }
            if ($noticeMessage !== '') {
                $result['notices'][] = __('ID %1: %2', $id, $noticeMessage)->render();
            }

            switch ($this->resultLogger->getStatus($response)) {
                case SyncResultLogger::STATUS_SYNCED:
                case SyncResultLogger::STATUS_WARNING:
                    $result[$response['type'] === 'created' ? 'created' : 'updated']++;
                    break;
                case SyncResultLogger::STATUS_SKIPPED:
                    $result['skipped']++;
                    break;
                default:
                    $result['failed']++;
                    $result['failed_ids'][] = (int)$id;
            }
        }

        return $result;
    }

    /**
     * Get the ids of the items whose content is the same on both hosts, with one remote list request
     *
     * Nothing is read nor requested when the unchanged items are not skipped. When the remote list cannot be
     * fetched, no item is skipped.
     *
     * @param string $type
     * @param int[] $ids
     * @return array{0: array<int, true>, 1: array<int, string>} unchanged item IDs as keys, and the identifiers
     *     of the items by ID
     */
    private function getUnchangedIds(string $type, array $ids): array
    {
        if (!$ids || !$this->changeDetector->isEnabled()) {
            return [[], []];
        }

        $ids = array_map('intval', $ids);
        try {
            $localHashes = $this->changeDetector->getLocalHashes($type, $ids);
            $identifiers = $this->changeDetector->getLocalIdentifiers($type, $ids);
            $remote = $this->apiHelper->getDataByIdentifiers($type, array_values($identifiers));
        } catch (\Exception $exception) {
            // The comparison is an optimization: without it every item is synced, as before
            $this->logger->error('CMS sync: the unchanged items cannot be found, all items are synced.', [
                'type' => $type,
                'ids' => count($ids),
                'exception' => $exception->getMessage(),
            ]);

            return [[], []];
        }
        if ($remote === null) {
            return [[], $identifiers];
        }

        $unchanged = [];
        foreach ($ids as $id) {
            $identifier = $identifiers[$id] ?? null;
            if ($identifier === null) {
                continue;
            }
            if ($this->changeDetector->isUnchanged($localHashes[$id] ?? null, $remote[$identifier] ?? [])) {
                $unchanged[$id] = true;
            }
        }

        return [$unchanged, $identifiers];
    }

    /**
     * Result of an item that is not synced because its content is the same on both hosts
     *
     * @param string $type
     * @param string $action
     * @param int $id
     * @return array{success: bool, type: string, error_message: string, notice_message: string}
     */
    private function skipUnchanged(string $type, string $action, int $id): array
    {
        $response = [
            'success' => false,
            'type' => '',
            'error_message' => '',
            'notice_message' => __('Skip - Unchanged')->render(),
        ];
        $this->resultLogger->logResult($type, $action, $id, $response);

        return $response;
    }

    /**
     * Result of an item that is not pulled because the overwrite is disabled
     *
     * @param string $type
     * @param int $id
     * @return array{success: bool, type: string, error_message: string, notice_message: string}
     */
    private function skipPull(string $type, int $id): array
    {
        $response = [
            'success' => false,
            'type' => '',
            'error_message' => '',
            'notice_message' => __('Skip - Overwrite disabled')->render(),
        ];
        $this->resultLogger->logResult($type, ApiHelper::REQUEST_SYNC_TYPE_PULL, $id, $response);

        return $response;
    }

    /**
     * Split the concatenated processor messages into lines without markup
     *
     * @param mixed $messages
     * @return string[]
     */
    private function splitMessages($messages): array
    {
        $lines = preg_split('/<br\s*\/?>|\R/i', (string)$messages) ?: [];

        return array_values(array_filter(array_map(static function (string $line): string {
            return trim(strip_tags($line));
        }, $lines)));
    }
}
