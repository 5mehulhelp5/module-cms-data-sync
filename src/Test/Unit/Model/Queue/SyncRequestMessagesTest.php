<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Queue;

use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\Queue\SyncRequestMessages;

class SyncRequestMessagesTest extends TestCase
{
    /**
     * Build the messages with a publisher telling whether cron runs the consumer
     *
     * @param ManagerInterface $messageManager
     * @param bool $isConsumerRunByCron
     * @return SyncRequestMessages
     */
    private function createMessages(ManagerInterface $messageManager, bool $isConsumerRunByCron): SyncRequestMessages
    {
        $syncPublisher = $this->createStub(SyncPublisher::class);
        $syncPublisher->method('isConsumerRunByCron')->willReturn($isConsumerRunByCron);

        return new SyncRequestMessages($messageManager, $syncPublisher);
    }

    /**
     * A request already queued or running only shows a notice
     *
     * @return void
     */
    public function testAlreadyQueuedRequest(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($this->once())->method('addNoticeMessage')
            ->with($this->stringContains('already queued or running'));
        $messageManager->expects($this->never())->method('addSuccessMessage');
        $messageManager->expects($this->never())->method('addWarningMessage');

        $this->createMessages($messageManager, false)->add(['queued' => false, 'items' => 0, 'already_queued' => 3]);
    }

    /**
     * A queued request shows a success message, without warning when cron runs the consumer
     *
     * @return void
     */
    public function testQueuedRequestWithCronConsumer(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($this->once())->method('addSuccessMessage')
            ->with($this->stringContains('The sync request has been queued.'));
        $messageManager->expects($this->never())->method('addNoticeMessage');
        $messageManager->expects($this->never())->method('addWarningMessage');

        $this->createMessages($messageManager, true)->add(['queued' => true, 'items' => 4, 'already_queued' => 0]);
    }

    /**
     * A queued request warns when the consumer is not started by cron, naming the consumer
     *
     * @return void
     */
    public function testQueuedRequestWithoutCronConsumer(): void
    {
        $messages = [];
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($this->once())->method('addSuccessMessage')
            ->willReturnCallback(function (string $message) use (&$messages, $messageManager) {
                $messages[] = 'success';

                return $messageManager;
            });
        $messageManager->expects($this->once())->method('addWarningMessage')
            ->willReturnCallback(function (string $message) use (&$messages, $messageManager) {
                $messages[] = 'warning';
                $this->assertStringContainsString(
                    '"sutunam.cms_data_sync" queue consumer is not started by cron',
                    $message
                );

                return $messageManager;
            });

        $this->createMessages($messageManager, false)->add(['queued' => true, 'items' => 4, 'already_queued' => 0]);

        $this->assertSame(['success', 'warning'], $messages, 'The warning follows the success message');
    }

    /**
     * A selection with items already queued is queued without them, and tells how many were left out
     *
     * @return void
     */
    public function testQueuedWithItemsAlreadyQueued(): void
    {
        $notices = [];
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($this->once())->method('addSuccessMessage')
            ->with($this->stringContains('Bulk Actions'));
        $messageManager->expects($this->once())->method('addNoticeMessage')
            ->willReturnCallback(function (string $message) use (&$notices, $messageManager) {
                $notices[] = $message;

                return $messageManager;
            });

        $this->createMessages($messageManager, true)->add(['queued' => true, 'items' => 4, 'already_queued' => 2]);

        $this->assertSame(
            ['2 selected item(s) are already queued or running and were not queued again.'],
            $notices
        );
    }

    /**
     * The consumer warning alone is added only when cron does not run the consumer
     *
     * @return void
     */
    public function testAddConsumerWarning(): void
    {
        foreach ([true => 0, false => 1] as $isRunByCron => $expectedWarnings) {
            $messageManager = $this->createMock(ManagerInterface::class);
            $messageManager->expects($this->exactly($expectedWarnings))->method('addWarningMessage');
            $messageManager->expects($this->never())->method('addSuccessMessage');

            $this->createMessages($messageManager, (bool)$isRunByCron)->addConsumerWarning();
        }
    }
}
