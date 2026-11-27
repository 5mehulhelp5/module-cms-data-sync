<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Queue;

use Magento\AsynchronousOperations\Api\Data\OperationInterface;
use Magento\AsynchronousOperations\Api\Data\OperationInterfaceFactory;
use Magento\AsynchronousOperations\Api\SaveMultipleOperationsInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Bulk\BulkManagementInterface;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\RuntimeException;
use Magento\Framework\Exception\StateException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

/**
 * Queue a pull/push as a bulk action, so it runs in the background instead of the admin request
 *
 * The request is split into operations of the configured number of items. Their status is shown, and the failed
 * ones can be retried, in System > Action Logs > Bulk Actions.
 */
class SyncPublisher
{
    public const TOPIC = 'sutunam.cms_data_sync.bulk';

    public const CONSUMER = 'sutunam.cms_data_sync';

    /**
     * Lock of the check of the open requests and the scheduling, so that two clicks cannot queue the same items
     */
    private const SCHEDULE_LOCK = 'sutunam_cms_data_sync_schedule';

    private const SCHEDULE_LOCK_TIMEOUT = 10;

    /**
     * @var BulkManagementInterface
     */
    private $bulkManagement;

    /**
     * @var OperationInterfaceFactory
     */
    private $operationFactory;

    /**
     * @var SaveMultipleOperationsInterface
     */
    private $saveMultipleOperations;

    /**
     * @var IdentityGeneratorInterface
     */
    private $identityService;

    /**
     * @var SyncOperations
     */
    private $syncOperations;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var ProcessorFactory
     */
    private $processorFactory;

    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var ConfigHelper
     */
    private $configHelper;

    /**
     * Constructor
     *
     * @param BulkManagementInterface $bulkManagement
     * @param OperationInterfaceFactory $operationFactory
     * @param SaveMultipleOperationsInterface $saveMultipleOperations
     * @param IdentityGeneratorInterface $identityService
     * @param SyncOperations $syncOperations
     * @param LockManagerInterface $lockManager
     * @param ProcessorFactory $processorFactory
     * @param DeploymentConfig $deploymentConfig
     * @param SyncResultLogger $resultLogger
     * @param LoggerInterface $logger
     * @param ConfigHelper $configHelper
     */
    public function __construct(
        BulkManagementInterface $bulkManagement,
        OperationInterfaceFactory $operationFactory,
        SaveMultipleOperationsInterface $saveMultipleOperations,
        IdentityGeneratorInterface $identityService,
        SyncOperations $syncOperations,
        LockManagerInterface $lockManager,
        ProcessorFactory $processorFactory,
        DeploymentConfig $deploymentConfig,
        SyncResultLogger $resultLogger,
        LoggerInterface $logger,
        ConfigHelper $configHelper
    ) {
        $this->bulkManagement = $bulkManagement;
        $this->operationFactory = $operationFactory;
        $this->saveMultipleOperations = $saveMultipleOperations;
        $this->identityService = $identityService;
        $this->syncOperations = $syncOperations;
        $this->lockManager = $lockManager;
        $this->processorFactory = $processorFactory;
        $this->deploymentConfig = $deploymentConfig;
        $this->resultLogger = $resultLogger;
        $this->logger = $logger;
        $this->configHelper = $configHelper;
    }

    /**
     * Check that a sync can be run for this CMS type and action
     *
     * @param string $type
     * @param string $action
     * @return bool
     */
    public function isValidRequest(string $type, string $action): bool
    {
        return $this->processorFactory->hasProcessor($type)
            && in_array($action, [ApiHelper::REQUEST_SYNC_TYPE_PULL, ApiHelper::REQUEST_SYNC_TYPE_PUSH], true);
    }

    /**
     * Queue a sync request as a bulk action
     *
     * "Push all" is queued as the operations of all the local item ids. "Pull all" is one operation: it goes
     * through the remote list, which is only known by the consumer.
     * The items of an operation still open (queued or running) are not queued again: the same "Sync All" is
     * refused, and a selection or a "Push all" is queued without its items already queued.
     *
     * @param string $type
     * @param string $action
     * @param int[]|null $ids null to sync all items
     * @param int $adminUserId owner of the bulk action
     * @param string $adminUser admin user name logged with the failed items
     * @param string $locale admin interface locale of the result messages
     * @return array{queued: bool, items: int, already_queued: int} "queued" is false when the whole request is
     *     already queued; "items" is the number of queued items, 0 for "Pull all"
     * @throws \InvalidArgumentException when the type or action is not supported
     * @throws LocalizedException when there is no item to sync or the bulk action cannot be scheduled
     * @throws StateException when another request is being queued
     */
    public function publish(
        string $type,
        string $action,
        ?array $ids,
        int $adminUserId,
        string $adminUser,
        string $locale = ''
    ): array {
        if (!$this->isValidRequest($type, $action)) {
            throw new \InvalidArgumentException(sprintf('Unsupported CMS sync request "%s %s"', $action, $type));
        }
        if ($ids !== null) {
            $ids = $this->normalizeIds($ids, $type);
        }

        if (!$this->lockManager->lock(self::SCHEDULE_LOCK, self::SCHEDULE_LOCK_TIMEOUT)) {
            throw new StateException(__('Another CMS sync request is being queued. Please try again.'));
        }
        try {
            return $this->schedule($type, $action, $ids, $adminUserId, $adminUser, $locale);
        } finally {
            $this->lockManager->unlock(self::SCHEDULE_LOCK);
        }
    }

    /**
     * Check if the queue consumer is started by the cron consumers runner
     *
     * @return bool
     */
    public function isConsumerRunByCron(): bool
    {
        try {
            if (!$this->deploymentConfig->get('cron_consumers_runner/cron_run', true)) {
                return false;
            }
            $consumers = (array)$this->deploymentConfig->get('cron_consumers_runner/consumers', []);
        } catch (FileSystemException|RuntimeException $e) {
            $this->logger->warning('Cannot read the cron consumers runner config: ' . $e->getMessage());
            return true;
        }

        return !$consumers || in_array(self::CONSUMER, $consumers, true);
    }

    /**
     * Get the description of a bulk action, as shown in System > Action Logs > Bulk Actions
     *
     * @param string $type
     * @param string $action
     * @param bool $isAll
     * @param int $items
     * @return string
     */
    public function getDescription(string $type, string $action, bool $isAll, int $items): string
    {
        $actionLabel = $action === ApiHelper::REQUEST_SYNC_TYPE_PULL ? __('Pull') : __('Push');
        if ($isAll) {
            return __('CMS Data Sync - %1 all %2 items', $actionLabel, $type)->render();
        }

        return __('CMS Data Sync - %1 %2 selected %3 item(s)', $actionLabel, $items, $type)->render();
    }

    /**
     * Schedule the bulk action of the items not queued yet
     *
     * @param string $type
     * @param string $action
     * @param int[]|null $ids
     * @param int $adminUserId
     * @param string $adminUser
     * @param string $locale
     * @return array{queued: bool, items: int, already_queued: int}
     * @throws LocalizedException
     */
    private function schedule(
        string $type,
        string $action,
        ?array $ids,
        int $adminUserId,
        string $adminUser,
        string $locale
    ): array {
        $isAll = $ids === null;
        $key = $type . '|' . $action;
        $open = $this->syncOperations->getOpenRequests();
        // A "Sync All" still open: the same one is not queued again. A "Pull all" (one operation without ids) also
        // covers a selection; a "Push all" covers only its ids still open, compared below: not the items created
        // after it was queued, nor the items of its batches already done.
        if (isset($open['all'][$key])
            && ($ids === null || $action === ApiHelper::REQUEST_SYNC_TYPE_PULL)
        ) {
            return ['queued' => false, 'items' => 0, 'already_queued' => $ids === null ? 0 : count($ids)];
        }

        if ($ids === null && $action === ApiHelper::REQUEST_SYNC_TYPE_PUSH) {
            $ids = $this->normalizeIds($this->processorFactory->getCollection($type)->getAllIds(), $type);
        }
        $alreadyQueued = 0;
        if ($ids !== null) {
            // "Push all" too: the items of a selection still open are pushed by it
            $openIds = array_keys($open['ids'][$key] ?? []);
            $newIds = array_values(array_diff($ids, $openIds));
            $alreadyQueued = count($ids) - count($newIds);
            if (!$newIds) {
                return ['queued' => false, 'items' => 0, 'already_queued' => $alreadyQueued];
            }
            $ids = $newIds;
        }

        $batches = $ids === null ? [null] : array_chunk($ids, $this->configHelper->getItemsPerMessage());
        $bulkUuid = $this->identityService->generateId();
        $description = $this->getDescription($type, $action, $isAll, $ids === null ? 0 : count($ids));
        $operations = [];
        foreach ($batches as $index => $batchIds) {
            $operations[] = $this->createOperation($bulkUuid, $index, [
                'type' => $type,
                'action' => $action,
                'ids' => $batchIds,
                'all' => $isAll,
                'admin_user' => $adminUser,
                'locale' => $locale,
            ]);
        }

        try {
            // The bulk is created first, then its operations are saved as open, then published: the consumer may
            // run an operation before this method returns, and the operations already queued must be known
            if (!$this->bulkManagement->scheduleBulk($bulkUuid, [], $description, $adminUserId)) {
                throw new LocalizedException(__('The bulk action could not be created.'));
            }
            $this->saveMultipleOperations->execute($operations);
            if (!$this->bulkManagement->scheduleBulk($bulkUuid, $operations, $description, $adminUserId)) {
                throw new LocalizedException(__('The operations could not be queued.'));
            }
        } catch (\Exception $e) {
            $this->deleteBulk($bulkUuid);
            if ($ids !== null) {
                $this->resultLogger->setRequestedBy($adminUser);
                $this->resultLogger->logRequestFailed($type, $action, $ids, $e->getMessage());
            }
            throw new LocalizedException(
                __('The sync request could not be queued: %1', $e->getMessage()),
                $e
            );
        }

        return ['queued' => true, 'items' => $ids === null ? 0 : count($ids), 'already_queued' => $alreadyQueued];
    }

    /**
     * Create an open operation of the bulk action
     *
     * @param string $bulkUuid
     * @param int $key
     * @param array $data
     * @return OperationInterface
     */
    private function createOperation(string $bulkUuid, int $key, array $data): OperationInterface
    {
        return $this->operationFactory->create([
            'data' => [
                OperationInterface::BULK_ID => $bulkUuid,
                OperationInterface::ID => $key,
                OperationInterface::TOPIC_NAME => self::TOPIC,
                OperationInterface::SERIALIZED_DATA => $this->syncOperations->encode($data),
                OperationInterface::STATUS => OperationInterface::STATUS_TYPE_OPEN,
            ],
        ]);
    }

    /**
     * Delete a bulk action that could not be queued, with its operations
     *
     * @param string $bulkUuid
     * @return void
     */
    private function deleteBulk(string $bulkUuid): void
    {
        try {
            $this->bulkManagement->deleteBulk($bulkUuid);
        } catch (\Exception $e) {
            $this->logger->error(
                'Cannot delete the CMS sync bulk action that was not queued: ' . $e->getMessage(),
                ['bulk_uuid' => $bulkUuid]
            );
        }
    }

    /**
     * Keep the valid ids once each, in their order
     *
     * @param array $ids
     * @param string $type
     * @return int[]
     * @throws LocalizedException when no valid id is left
     */
    private function normalizeIds(array $ids, string $type): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            throw new LocalizedException(__('There is no %1 item to sync.', $type));
        }

        return $ids;
    }
}
