<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Queue;

use Magento\AsynchronousOperations\Api\Data\OperationInterface;
use Magento\Framework\App\Area;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\RendererInterface;
use Magento\Framework\TranslateInterface;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Sutunam\CmsDataSync\Model\SyncRunner;

/**
 * Run a queued operation of a pull/push bulk action and save its result
 *
 * The result is shown in System > Action Logs > Bulk Actions. An operation with failed items keeps only them
 * and can be retried there; a run that could not be done (remote host unreachable, another sync running) can be
 * retried too.
 */
class SyncConsumer
{
    /**
     * Some items failed: only them are synced again by a retry
     */
    public const ERROR_ITEMS_FAILED = 1;

    /**
     * The run stopped or reported an error, e.g. the remote list could not be fetched
     */
    public const ERROR_RUN_FAILED = 2;

    /**
     * Another sync of the same CMS type was still running
     */
    public const ERROR_BUSY = 3;

    /**
     * Seconds an operation waits for the running sync of the same CMS type
     */
    private const LOCK_WAIT = 900;

    /**
     * Prefix of the lock of a CMS type, also taken by the Sync button of the edit screen
     */
    public const TYPE_LOCK_PREFIX = 'sutunam_cms_data_sync_';

    /**
     * Separator of the lines of a result message
     */
    private const LINE_SEPARATOR = ' | ';

    /**
     * @var SyncRunner
     */
    private $syncRunner;

    /**
     * @var SyncPublisher
     */
    private $syncPublisher;

    /**
     * @var SyncOperations
     */
    private $syncOperations;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var TranslateInterface
     */
    private $translate;

    /**
     * @var RendererInterface
     */
    private $phraseRenderer;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var SyncResultLines
     */
    private $resultLines;

    /**
     * Constructor
     *
     * @param SyncRunner $syncRunner
     * @param SyncPublisher $syncPublisher
     * @param SyncOperations $syncOperations
     * @param LockManagerInterface $lockManager
     * @param TranslateInterface $translate
     * @param RendererInterface $phraseRenderer
     * @param SyncResultLogger $resultLogger
     * @param LoggerInterface $logger
     * @param SyncResultLines $resultLines
     */
    public function __construct(
        SyncRunner $syncRunner,
        SyncPublisher $syncPublisher,
        SyncOperations $syncOperations,
        LockManagerInterface $lockManager,
        TranslateInterface $translate,
        RendererInterface $phraseRenderer,
        SyncResultLogger $resultLogger,
        LoggerInterface $logger,
        SyncResultLines $resultLines
    ) {
        $this->syncRunner = $syncRunner;
        $this->syncPublisher = $syncPublisher;
        $this->syncOperations = $syncOperations;
        $this->lockManager = $lockManager;
        $this->translate = $translate;
        $this->phraseRenderer = $phraseRenderer;
        $this->resultLogger = $resultLogger;
        $this->logger = $logger;
        $this->resultLines = $resultLines;
    }

    /**
     * Run one operation and save its result
     *
     * @param OperationInterface $operation
     * @return void
     */
    public function process(OperationInterface $operation): void
    {
        $serializedData = (string)$operation->getSerializedData();
        $request = $this->syncOperations->decode($serializedData);
        if ($request === null || !$this->syncPublisher->isValidRequest($request['type'], $request['action'])) {
            $this->logger->error('Invalid CMS sync operation', ['data' => $serializedData]);
            $this->syncOperations->saveResult(
                $operation,
                OperationInterface::STATUS_TYPE_NOT_RETRIABLY_FAILED,
                null,
                __('Invalid CMS sync operation')->render(),
                $serializedData
            );
            return;
        }

        $this->loadTranslation($request['locale']);
        $this->resultLogger->setRequestedBy($request['admin_user']);
        $label = sprintf(
            '%s %s (bulk %s, operation %s)',
            $request['action'],
            $request['type'],
            (string)$operation->getBulkUuid(),
            (string)$operation->getId()
        );

        // One sync per CMS type at a time: the operation waits for the running one
        $lockName = self::TYPE_LOCK_PREFIX . strtolower($request['type']);
        if (!$this->lockManager->lock($lockName, self::LOCK_WAIT)) {
            $reason = __('Not synced: another sync of the same CMS type was running. Please retry.')->render();
            if ($request['ids'] !== null) {
                $this->resultLogger->logRequestFailed($request['type'], $request['action'], $request['ids'], $reason);
            }
            $this->logger->warning('Sync ' . $label . ': ' . $reason);
            $this->syncOperations->saveResult(
                $operation,
                OperationInterface::STATUS_TYPE_RETRIABLY_FAILED,
                self::ERROR_BUSY,
                $reason,
                $serializedData
            );
            return;
        }

        $this->logger->info('Sync ' . $label . ': started');
        $this->syncOperations->markStarted($operation);
        $startedAt = time();
        try {
            $result = $this->syncRunner->run(
                $request['type'],
                $request['action'],
                $request['ids'],
                $request['admin_user']
            );
        } catch (\Throwable $e) {
            $this->logger->critical(
                sprintf('Sync %s stopped: %s', $label, $e->getMessage()),
                ['exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            if ($request['ids'] !== null) {
                $this->resultLogger->logRequestFailed(
                    $request['type'],
                    $request['action'],
                    $request['ids'],
                    $e->getMessage()
                );
            }
            $this->syncOperations->saveResult(
                $operation,
                OperationInterface::STATUS_TYPE_RETRIABLY_FAILED,
                self::ERROR_RUN_FAILED,
                __('The sync stopped with an error: %1', $e->getMessage())->render(),
                $serializedData
            );
            return;
        } finally {
            $this->lockManager->unlock($lockName);
        }

        $this->saveRunResult($operation, $request, $result, time() - $startedAt, $label);
    }

    /**
     * Save the result of a run in the operation, and log it
     *
     * @param OperationInterface $operation
     * @param array $request decoded operation data
     * @param array $result result of SyncRunner::run()
     * @param int $duration seconds
     * @param string $label
     * @return void
     */
    private function saveRunResult(
        OperationInterface $operation,
        array $request,
        array $result,
        int $duration,
        string $label
    ): void {
        $summary = __(
            'Created: %1, updated: %2, skipped: %3, failed: %4. Duration: %5 s.',
            (int)($result['created'] ?? 0),
            (int)($result['updated'] ?? 0),
            (int)($result['skipped'] ?? 0),
            (int)($result['failed'] ?? 0),
            $duration
        )->render();
        $dropped = 0;
        // The same message for many items is one line with the number of items and their IDs
        $lines = $this->resultLines->render($this->resultLines->add(
            [],
            array_merge((array)($result['errors'] ?? []), (array)($result['notices'] ?? [])),
            $dropped
        ));
        $this->logger->info('Sync ' . $label . ': ' . $summary, ['lines' => $lines, 'dropped' => $dropped]);
        if ($dropped > 0) {
            // In the summary, so that the cut of a long message keeps it: the list below is not complete
            $summary .= ' ' . __('%1 more messages are only in var/log/cms-sync.log.', $dropped)->render();
        }

        $message = $summary . ($lines ? self::LINE_SEPARATOR . implode(self::LINE_SEPARATOR, $lines) : '');
        if (mb_strlen($message) > SyncOperations::MAX_MESSAGE_LENGTH) {
            $more = ' ... (var/log/cms-sync.log)';
            $message = mb_substr($message, 0, SyncOperations::MAX_MESSAGE_LENGTH - mb_strlen($more)) . $more;
        }

        $failedIds = array_values(array_map('intval', (array)($result['failed_ids'] ?? [])));
        $failed = (int)($result['failed'] ?? 0);
        $data = $request;
        if ($failedIds) {
            // A retry syncs the failed items only
            $data['ids'] = $failedIds;
            $status = OperationInterface::STATUS_TYPE_RETRIABLY_FAILED;
            $errorCode = self::ERROR_ITEMS_FAILED;
        } elseif ($request['ids'] === null && ($failed > 0 || !empty($result['errors']))) {
            // "Pull all"/"Push all" run by the processor: a retry runs it again
            $status = OperationInterface::STATUS_TYPE_RETRIABLY_FAILED;
            $errorCode = $failed > 0 ? self::ERROR_ITEMS_FAILED : self::ERROR_RUN_FAILED;
        } else {
            // An item synced with a warning (an error line without failed item) is done
            $status = OperationInterface::STATUS_TYPE_COMPLETE;
            $errorCode = null;
        }

        $this->syncOperations->saveResult(
            $operation,
            $status,
            $errorCode,
            $message,
            $this->syncOperations->encode($data)
        );
    }

    /**
     * Load the translations of the admin who queued the request
     *
     * @param string $locale
     * @return void
     */
    private function loadTranslation(string $locale): void
    {
        if ($locale === '') {
            return;
        }

        try {
            // The translation cache is per locale and area: no need to rebuild the dictionary for each message
            $this->translate->setLocale($locale)->loadData(Area::AREA_ADMINHTML);
            Phrase::setRenderer($this->phraseRenderer);
        } catch (\Exception $e) {
            $this->logger->warning('Cannot load the translations of ' . $locale . ': ' . $e->getMessage());
        }
    }
}
