<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Test\Unit\Model\History\DisabledHistoryTrait;

class ItemSyncerTest extends TestCase
{
    use DisabledHistoryTrait;

    /**
     * A pull calls the processor pull with the id as string and gives the completed result to the result logger
     *
     * @return void
     */
    public function testPullLogsCompletedResult(): void
    {
        $processor = $this->createMock(ProcessorInterface::class);
        $processor->expects($this->once())->method('pull')->with('12')->willReturn(['success' => true]);
        $processor->expects($this->never())->method('push');

        $expected = ['success' => true, 'type' => '', 'error_message' => '', 'notice_message' => ''];
        $resultLogger = $this->createMock(SyncResultLogger::class);
        $resultLogger->expects($this->once())->method('logResult')
            ->with(ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PULL, 12, $expected);

        $syncer = $this->createSyncer($resultLogger, $this->createStub(LoggerInterface::class));

        $this->assertSame(
            $expected,
            $syncer->sync($processor, ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PULL, 12)
        );
    }

    /**
     * A push calls the processor push and keeps every value of its response
     *
     * @return void
     */
    public function testPushKeepsResponse(): void
    {
        $response = ['success' => true, 'type' => 'created', 'notice_message' => 'n', 'extra' => 1];
        $processor = $this->createMock(ProcessorInterface::class);
        $processor->expects($this->never())->method('pull');
        $processor->expects($this->once())->method('push')->with('7')->willReturn($response);

        $syncer = $this->createSyncer(
            $this->createStub(SyncResultLogger::class),
            $this->createStub(LoggerInterface::class)
        );
        $result = $syncer->sync($processor, ApiHelper::CMS_TYPE_BLOCK, ApiHelper::REQUEST_SYNC_TYPE_PUSH, '7');

        $this->assertSame(
            ['success' => true, 'type' => 'created', 'error_message' => '', 'notice_message' => 'n', 'extra' => 1],
            $result
        );
    }

    /**
     * An exception of the processor is logged and returned as a failure, never thrown
     *
     * @return void
     */
    public function testExceptionIsReturnedAsFailure(): void
    {
        $cases = [
            'with message' => [new \RuntimeException('Remote timeout'), 'Remote timeout'],
            'without message' => [new \LogicException(''), \LogicException::class],
            'error' => [new \TypeError('Bad type'), 'Bad type'],
        ];
        foreach ($cases as $name => [$exception, $message]) {
            $processor = $this->createStub(ProcessorInterface::class);
            $processor->method('push')->willThrowException($exception);

            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('critical')
                ->with($this->stringStartsWith('Sync exception: push Widget ID 3: '));

            $expected = ['success' => false, 'type' => '', 'error_message' => $message, 'notice_message' => ''];
            $resultLogger = $this->createMock(SyncResultLogger::class);
            $resultLogger->expects($this->once())->method('logResult')
                ->with(ApiHelper::CMS_TYPE_WIDGET, ApiHelper::REQUEST_SYNC_TYPE_PUSH, 3, $expected);

            $syncer = $this->createSyncer($resultLogger, $logger);
            $this->assertSame(
                $expected,
                $syncer->sync($processor, ApiHelper::CMS_TYPE_WIDGET, ApiHelper::REQUEST_SYNC_TYPE_PUSH, 3),
                $name
            );
        }
    }

    /**
     * A pull runs through the history recorder, with the requester and the remote host name
     *
     * @return void
     */
    public function testPullIsTrackedByHistory(): void
    {
        $processor = $this->createMock(ProcessorInterface::class);
        $processor->expects($this->once())->method('pull')->with('5')->willReturn(['success' => true]);
        $resultLogger = $this->createStub(SyncResultLogger::class);
        $resultLogger->method('getRequestedBy')->willReturn('admin');
        $config = $this->createStub(Config::class);
        $config->method('getSiteName')->willReturn('DEV');

        $recorder = $this->createMock(HistoryRecorder::class);
        $recorder->expects($this->once())->method('track')
            ->with(
                ApiHelper::CMS_TYPE_BLOCK,
                5,
                $this->callback('is_callable'),
                HistoryRecorder::ACTION_PULL,
                'admin',
                'DEV'
            )
            ->willReturnCallback(fn (string $type, $id, callable $change) => $change());

        $syncer = new ItemSyncer($resultLogger, $this->createStub(LoggerInterface::class), $recorder, $config);
        $result = $syncer->sync($processor, ApiHelper::CMS_TYPE_BLOCK, ApiHelper::REQUEST_SYNC_TYPE_PULL, 5);

        $this->assertTrue($result['success']);
    }

    /**
     * A pull that throws through the history recorder is returned as a failure, never thrown
     *
     * @return void
     */
    public function testFailedPullIsReturnedAsFailure(): void
    {
        $processor = $this->createStub(ProcessorInterface::class);
        $processor->method('pull')->willThrowException(new \RuntimeException('media'));
        $recorder = $this->createStub(HistoryRecorder::class);
        $recorder->method('track')->willReturnCallback(fn (string $type, $id, callable $change) => $change());

        $syncer = $this->createSyncer(
            $this->createStub(SyncResultLogger::class),
            $this->createStub(LoggerInterface::class),
            $recorder
        );
        $result = $syncer->sync($processor, ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PULL, 3);

        $this->assertFalse($result['success']);
        $this->assertSame('media', $result['error_message']);
    }

    /**
     * A push changes the remote host only: my item gets no version
     *
     * @return void
     */
    public function testPushDoesNotRecordHistory(): void
    {
        $processor = $this->createStub(ProcessorInterface::class);
        $processor->method('push')->willReturn(['success' => true]);
        $recorder = $this->createMock(HistoryRecorder::class);
        $recorder->expects($this->never())->method('track');

        $syncer = $this->createSyncer(
            $this->createStub(SyncResultLogger::class),
            $this->createStub(LoggerInterface::class),
            $recorder
        );
        $syncer->sync($processor, ApiHelper::CMS_TYPE_WIDGET, ApiHelper::REQUEST_SYNC_TYPE_PUSH, 8);
    }

    /**
     * A run of the syncer is a run of the history: one version per item at most
     *
     * @return void
     */
    public function testRunIsForwardedToHistory(): void
    {
        $recorder = $this->createMock(HistoryRecorder::class);
        $recorder->expects($this->once())->method('beginRun');
        $recorder->expects($this->once())->method('endRun');

        $syncer = $this->createSyncer(
            $this->createStub(SyncResultLogger::class),
            $this->createStub(LoggerInterface::class),
            $recorder
        );
        $syncer->beginRun();
        $syncer->endRun();
    }

    /**
     * Create the syncer, without sync history
     *
     * @param SyncResultLogger $resultLogger
     * @param LoggerInterface $logger
     * @param HistoryRecorder|null $historyRecorder
     * @return ItemSyncer
     */
    private function createSyncer(
        SyncResultLogger $resultLogger,
        LoggerInterface $logger,
        ?HistoryRecorder $historyRecorder = null
    ): ItemSyncer {
        return new ItemSyncer(
            $resultLogger,
            $logger,
            $historyRecorder ?? $this->createDisabledHistoryRecorder(),
            $this->createStub(Config::class)
        );
    }
}
