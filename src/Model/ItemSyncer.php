<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model;

use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;

/**
 * Pull or push one CMS item and log it when it fails
 *
 * Used by every per-item sync: "all" runs, selected ids, the edit screen button. One failing item
 * never throws, so it never stops a run. The version of my item before a pull is kept in the sync history.
 */
class ItemSyncer
{
    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var HistoryRecorder
     */
    private $historyRecorder;

    /**
     * @var ConfigHelper
     */
    private $configHelper;

    /**
     * Constructor
     *
     * @param SyncResultLogger $resultLogger
     * @param LoggerInterface $logger
     * @param HistoryRecorder $historyRecorder
     * @param ConfigHelper $configHelper
     */
    public function __construct(
        SyncResultLogger $resultLogger,
        LoggerInterface $logger,
        HistoryRecorder $historyRecorder,
        ConfigHelper $configHelper
    ) {
        $this->resultLogger = $resultLogger;
        $this->logger = $logger;
        $this->historyRecorder = $historyRecorder;
        $this->configHelper = $configHelper;
    }

    /**
     * Start a run of several items: each item of the run gets one sync history version at most
     *
     * @return void
     */
    public function beginRun(): void
    {
        $this->historyRecorder->beginRun();
    }

    /**
     * End the run started by beginRun()
     *
     * @return void
     */
    public function endRun(): void
    {
        $this->historyRecorder->endRun();
    }

    /**
     * Pull or push one item; the result always contains success, type, error_message and notice_message
     *
     * @param ProcessorInterface $processor
     * @param string $type CMS type of the processor
     * @param string $action
     * @param string|int $id
     * @return array
     */
    public function sync(ProcessorInterface $processor, string $type, string $action, $id): array
    {
        $result = ['success' => false, 'type' => '', 'error_message' => '', 'notice_message' => ''];
        try {
            $response = $action === ApiHelper::REQUEST_SYNC_TYPE_PULL
                // The version of my item before the pull is kept, also when the pull failed after saving it
                ? $this->historyRecorder->track(
                    $type,
                    $id,
                    fn () => $processor->pull((string)$id),
                    HistoryRecorder::ACTION_PULL,
                    $this->resultLogger->getRequestedBy(),
                    (string)$this->configHelper->getSiteName()
                )
                : $processor->push((string)$id);
        } catch (\Throwable $e) {
            $this->logger->critical(
                sprintf('Sync exception: %s %s ID %s: %s', $action, $type, (string)$id, $e->getMessage()),
                ['exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            $response = ['error_message' => $e->getMessage() ?: get_class($e)];
        }

        $result = array_merge($result, (array)$response);
        $this->resultLogger->logResult($type, $action, (int)$id, $result);

        return $result;
    }
}
