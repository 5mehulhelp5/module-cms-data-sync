<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Queue;

use Magento\Framework\Message\ManagerInterface;

/**
 * Admin messages shown after a sync request is sent to the queue
 */
class SyncRequestMessages
{
    /**
     * @var ManagerInterface
     */
    private $messageManager;

    /**
     * @var SyncPublisher
     */
    private $syncPublisher;

    /**
     * Constructor
     *
     * @param ManagerInterface $messageManager
     * @param SyncPublisher $syncPublisher
     */
    public function __construct(ManagerInterface $messageManager, SyncPublisher $syncPublisher)
    {
        $this->messageManager = $messageManager;
        $this->syncPublisher = $syncPublisher;
    }

    /**
     * Add the messages matching the publish result
     *
     * The result has the keys "queued" (bool), "items" and "already_queued" (int).
     *
     * @param array $result result of SyncPublisher::publish()
     * @return void
     */
    public function add(array $result): void
    {
        $alreadyQueued = (int)($result['already_queued'] ?? 0);
        if (empty($result['queued'])) {
            $this->messageManager->addNoticeMessage(
                __(
                    'The same sync request is already queued or running. '
                    . 'Its result will be shown in System > Action Logs > Bulk Actions.'
                )->render()
            );
            return;
        }

        $this->messageManager->addSuccessMessage(
            __(
                'The sync request has been queued. '
                . 'Its result will be shown in System > Action Logs > Bulk Actions, '
                . 'where the failed items can be retried.'
            )->render()
        );
        if ($alreadyQueued > 0) {
            $this->messageManager->addNoticeMessage(__(
                '%1 selected item(s) are already queued or running and were not queued again.',
                $alreadyQueued
            )->render());
        }
        $this->addConsumerWarning();
    }

    /**
     * Warn when the queue consumer is not started by cron, so the queued requests would wait forever
     *
     * @return void
     */
    public function addConsumerWarning(): void
    {
        if ($this->syncPublisher->isConsumerRunByCron()) {
            return;
        }
        $this->messageManager->addWarningMessage(__(
            'The "%1" queue consumer is not started by cron on this server. '
            . 'The request will only be processed once the consumer is started.',
            SyncPublisher::CONSUMER
        )->render());
    }
}
