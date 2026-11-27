<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Queue;

use Magento\AsynchronousOperations\Api\Data\OperationInterface;
use Magento\AsynchronousOperations\Api\Data\OperationInterfaceFactory;
use Magento\AsynchronousOperations\Api\SaveMultipleOperationsInterface;
use Magento\AsynchronousOperations\Model\Operation;
use Magento\AsynchronousOperations\Model\OperationStatusValidator;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Bulk\BulkManagementInterface;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\RuntimeException;
use Magento\Framework\Exception\StateException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\Phrase;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\Queue\SyncOperations;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class SyncPublisherTest extends TestCase
{
    private const UUID = 'b1d4c0de-0000-4000-8000-000000000001';

    /**
     * Calls of scheduleBulk(), as [uuid, operation data list, description, user id]
     *
     * @var array<int, array{0: string, 1: array, 2: string, 3: int}>
     */
    private $scheduled = [];

    /**
     * Data of the operations saved as open
     *
     * @var array<int, array>
     */
    private $savedOperations = [];

    /**
     * Results of the successive scheduleBulk() calls
     *
     * @var bool[]
     */
    private $scheduleResults = [];

    /**
     * Open requests returned by SyncOperations::getOpenRequests()
     *
     * @var array
     */
    private $openRequests = ['all' => [], 'ids' => []];

    /**
     * @var BulkManagementInterface|MockObject
     */
    private $bulkManagement;

    /**
     * @var LockManagerInterface|MockObject
     */
    private $lockManager;

    /**
     * @var ProcessorFactory|MockObject
     */
    private $processorFactory;

    /**
     * @var DeploymentConfig|MockObject
     */
    private $deploymentConfig;

    /**
     * @var SyncResultLogger|MockObject
     */
    private $resultLogger;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var int
     */
    private $itemsPerMessage = 30;

    /**
     * Create the collaborators
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scheduled = [];
        $this->savedOperations = [];
        $this->scheduleResults = [];
        $this->openRequests = ['all' => [], 'ids' => []];
        $this->itemsPerMessage = 30;

        $this->bulkManagement = $this->createBulkManagement(false);
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->processorFactory = $this->createStub(ProcessorFactory::class);
        $this->processorFactory->method('hasProcessor')->willReturnCallback(static function ($type): bool {
            return in_array($type, ['Page', 'Block', 'Widget'], true);
        });
        $this->deploymentConfig = $this->createStub(DeploymentConfig::class);
        $this->resultLogger = $this->createStub(SyncResultLogger::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    /**
     * Create the bulk management, recording the scheduled bulks
     *
     * @param bool $withExpectations a mock instead of a stub
     * @return BulkManagementInterface|MockObject
     */
    private function createBulkManagement(bool $withExpectations)
    {
        $bulkManagement = $withExpectations
            ? $this->createMock(BulkManagementInterface::class)
            : $this->createStub(BulkManagementInterface::class);
        $bulkManagement->method('scheduleBulk')->willReturnCallback(
            function ($uuid, array $operations, $description, $userId): bool {
                $this->scheduled[] = [
                    (string)$uuid,
                    array_map(static function ($operation): array {
                        return $operation->getData();
                    }, $operations),
                    (string)$description,
                    (int)$userId,
                ];

                return $this->scheduleResults ? array_shift($this->scheduleResults) : true;
            }
        );

        return $bulkManagement;
    }

    /**
     * Create the publisher with the current collaborators
     *
     * @return SyncPublisher
     */
    private function createPublisher(): SyncPublisher
    {
        $operationFactory = $this->createStub(OperationInterfaceFactory::class);
        $operationFactory->method('create')->willReturnCallback(function (array $arguments) {
            return new Operation($this->createStub(OperationStatusValidator::class), $arguments['data']);
        });
        $saveMultipleOperations = $this->createStub(SaveMultipleOperationsInterface::class);
        $saveMultipleOperations->method('execute')->willReturnCallback(function (array $operations): void {
            foreach ($operations as $operation) {
                $this->savedOperations[] = $operation->getData();
            }
        });
        $identityService = $this->createStub(IdentityGeneratorInterface::class);
        $identityService->method('generateId')->willReturn(self::UUID);
        $syncOperations = $this->createStub(SyncOperations::class);
        $syncOperations->method('getOpenRequests')->willReturnCallback(function (): array {
            return $this->openRequests;
        });
        $syncOperations->method('encode')->willReturnCallback(static function (array $data): string {
            return (string)json_encode($data);
        });
        $configHelper = $this->createStub(ConfigHelper::class);
        $configHelper->method('getItemsPerMessage')->willReturnCallback(function (): int {
            return $this->itemsPerMessage;
        });

        return new SyncPublisher(
            $this->bulkManagement,
            $operationFactory,
            $saveMultipleOperations,
            $identityService,
            $syncOperations,
            $this->lockManager,
            $this->processorFactory,
            $this->deploymentConfig,
            $this->resultLogger,
            $this->logger,
            $configHelper
        );
    }

    /**
     * Decode the data of the saved operations
     *
     * @return array<int, array>
     */
    private function getSavedRequests(): array
    {
        return array_map(static function (array $operation): array {
            return json_decode($operation[OperationInterface::SERIALIZED_DATA], true);
        }, $this->savedOperations);
    }

    /**
     * Only the Page, Block and Widget pull/push are valid
     *
     * @return void
     */
    public function testIsValidRequest(): void
    {
        $publisher = $this->createPublisher();

        $this->assertTrue($publisher->isValidRequest('Page', 'pull'));
        $this->assertTrue($publisher->isValidRequest('Widget', 'push'));
        $this->assertFalse($publisher->isValidRequest('Product', 'pull'));
        $this->assertFalse($publisher->isValidRequest('Page', 'sync'));
    }

    /**
     * An invalid request is refused before anything is queued
     *
     * @return void
     */
    public function testPublishRejectsInvalidRequest(): void
    {
        $this->bulkManagement = $this->createBulkManagement(true);
        $this->bulkManagement->expects($this->never())->method('scheduleBulk');

        $this->expectException(\InvalidArgumentException::class);
        $this->createPublisher()->publish('Product', 'pull', [1], 5, 'admin');
    }

    /**
     * Selected ids are normalized and split into open operations of a new bulk action
     *
     * @return void
     */
    public function testSelectedIdsAreQueuedInOperations(): void
    {
        $this->itemsPerMessage = 2;

        $result = $this->createPublisher()->publish('Page', 'push', [3, '1', 3, 2, 0], 5, 'john', 'fr_FR');

        $this->assertSame(['queued' => true, 'items' => 3, 'already_queued' => 0], $result);
        $this->assertCount(2, $this->scheduled, 'The bulk is created empty, then its operations are queued');
        $this->assertSame([self::UUID, [], 'CMS Data Sync - Push 3 selected Page item(s)', 5], $this->scheduled[0]);
        $this->assertSame($this->savedOperations, $this->scheduled[1][1], 'The queued operations are the saved ones');
        $this->assertSame(
            [
                [
                    'type' => 'Page',
                    'action' => 'push',
                    'ids' => [3, 1],
                    'all' => false,
                    'admin_user' => 'john',
                    'locale' => 'fr_FR',
                ],
                [
                    'type' => 'Page',
                    'action' => 'push',
                    'ids' => [2],
                    'all' => false,
                    'admin_user' => 'john',
                    'locale' => 'fr_FR',
                ],
            ],
            $this->getSavedRequests()
        );
        foreach ($this->savedOperations as $key => $operation) {
            $this->assertSame(self::UUID, $operation[OperationInterface::BULK_ID]);
            $this->assertSame($key, $operation[OperationInterface::ID]);
            $this->assertSame(SyncPublisher::TOPIC, $operation[OperationInterface::TOPIC_NAME]);
            $this->assertSame(OperationInterface::STATUS_TYPE_OPEN, $operation[OperationInterface::STATUS]);
        }
    }

    /**
     * "Push all" is queued as operations of all the local ids, marked as "all"
     *
     * @return void
     */
    public function testPushAllQueuesAllLocalIds(): void
    {
        $collection = $this->createStub(AbstractCollection::class);
        $collection->method('getAllIds')->willReturn(['4', '8']);
        $this->processorFactory->method('getCollection')->willReturn($collection);

        $result = $this->createPublisher()->publish('Block', 'push', null, 5, 'john');

        $this->assertSame(['queued' => true, 'items' => 2, 'already_queued' => 0], $result);
        $this->assertSame('CMS Data Sync - Push all Block items', $this->scheduled[0][2]);
        $requests = $this->getSavedRequests();
        $this->assertCount(1, $requests);
        $this->assertSame([4, 8], $requests[0]['ids']);
        $this->assertTrue($requests[0]['all']);
    }

    /**
     * "Push all" leaves out the items of a selection still open
     *
     * @return void
     */
    public function testPushAllLeavesOutOpenItems(): void
    {
        $collection = $this->createStub(AbstractCollection::class);
        $collection->method('getAllIds')->willReturn(['4', '8', '9']);
        $this->processorFactory->method('getCollection')->willReturn($collection);
        $this->openRequests = ['all' => [], 'ids' => ['Block|push' => [8 => true], 'Block|pull' => [4 => true]]];

        $result = $this->createPublisher()->publish('Block', 'push', null, 5, 'john');

        $this->assertSame(['queued' => true, 'items' => 2, 'already_queued' => 1], $result);
        $this->assertSame([4, 9], $this->getSavedRequests()[0]['ids']);
        $this->assertTrue($this->getSavedRequests()[0]['all']);
    }

    /**
     * "Pull all" is one operation without ids
     *
     * @return void
     */
    public function testPullAllIsOneOperation(): void
    {
        $result = $this->createPublisher()->publish('Widget', 'pull', null, 5, 'john');

        $this->assertSame(['queued' => true, 'items' => 0, 'already_queued' => 0], $result);
        $requests = $this->getSavedRequests();
        $this->assertCount(1, $requests);
        $this->assertNull($requests[0]['ids']);
        $this->assertTrue($requests[0]['all']);
        $this->assertSame('CMS Data Sync - Pull all Widget items', $this->scheduled[0][2]);
    }

    /**
     * A selection without a valid id is refused
     *
     * @return void
     */
    public function testNoItemToSync(): void
    {
        $this->bulkManagement = $this->createBulkManagement(true);
        $this->bulkManagement->expects($this->never())->method('scheduleBulk');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('There is no Page item to sync.');
        $this->createPublisher()->publish('Page', 'push', [0, 'abc'], 5, 'john');
    }

    /**
     * The same "Sync All" still open is not queued again; an open "Pull all" also covers a selection
     *
     * @return void
     */
    public function testOpenSyncAllIsNotQueuedAgain(): void
    {
        $this->openRequests = ['all' => ['Page|push' => true, 'Page|pull' => true], 'ids' => []];
        $this->bulkManagement = $this->createBulkManagement(true);
        $this->bulkManagement->expects($this->never())->method('scheduleBulk');
        $publisher = $this->createPublisher();

        $this->assertSame(
            ['queued' => false, 'items' => 0, 'already_queued' => 0],
            $publisher->publish('Page', 'push', null, 5, 'john')
        );
        $this->assertSame(
            ['queued' => false, 'items' => 0, 'already_queued' => 0],
            $publisher->publish('Page', 'pull', null, 5, 'john')
        );
        $this->assertSame(
            ['queued' => false, 'items' => 0, 'already_queued' => 2],
            $publisher->publish('Page', 'pull', [7, 9], 5, 'john')
        );
    }

    /**
     * An open "Push all" covers only its ids still open: the other selected items are queued
     *
     * @return void
     */
    public function testOpenPushAllQueuesTheItemsItDoesNotCover(): void
    {
        $this->openRequests = ['all' => ['Page|push' => true], 'ids' => ['Page|push' => [7 => true]]];

        $result = $this->createPublisher()->publish('Page', 'push', [5, 7, 3001], 5, 'john');

        $this->assertSame(['queued' => true, 'items' => 2, 'already_queued' => 1], $result);
        $this->assertSame([5, 3001], $this->getSavedRequests()[0]['ids']);
        $this->assertFalse($this->getSavedRequests()[0]['all']);
    }

    /**
     * The open items of the same type and action are left out of a selection; another action is not
     *
     * @return void
     */
    public function testOpenItemsAreLeftOut(): void
    {
        $this->openRequests = ['all' => [], 'ids' => ['Page|push' => [1 => true, 3 => true]]];

        $publisher = $this->createPublisher();
        $this->assertSame(
            ['queued' => true, 'items' => 1, 'already_queued' => 2],
            $publisher->publish('Page', 'push', [1, 2, 3], 5, 'john')
        );
        $this->assertSame([2], $this->getSavedRequests()[0]['ids']);

        $this->assertSame(
            ['queued' => false, 'items' => 0, 'already_queued' => 2],
            $publisher->publish('Page', 'push', [3, 1, 1], 5, 'john'),
            'Every selected item is already queued'
        );
        $this->assertSame(
            ['queued' => true, 'items' => 2, 'already_queued' => 0],
            $publisher->publish('Page', 'pull', [1, 3], 5, 'john'),
            'A pull of the same items is another request'
        );
    }

    /**
     * When the operations cannot be queued, the bulk is deleted, the items are logged as failed and the
     * reason is thrown
     *
     * @return void
     */
    public function testScheduleFailureDeletesTheBulk(): void
    {
        $this->scheduleResults = [true, false];
        $this->bulkManagement = $this->createBulkManagement(true);
        $this->bulkManagement->expects($this->once())->method('deleteBulk')->with(self::UUID);
        $this->resultLogger = $this->createMock(SyncResultLogger::class);
        $this->resultLogger->expects($this->once())->method('setRequestedBy')->with('john');
        $this->resultLogger->expects($this->once())->method('logRequestFailed')
            ->with('Block', 'push', [1, 2], 'The operations could not be queued.');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The sync request could not be queued: The operations could not be queued.');
        $this->createPublisher()->publish('Block', 'push', [1, 2], 5, 'john');
    }

    /**
     * A bulk that cannot be created queues nothing, and a failing deletion is only logged
     *
     * @return void
     */
    public function testBulkCreationFailure(): void
    {
        $this->scheduleResults = [false];
        $this->bulkManagement->method('deleteBulk')->willThrowException(new \RuntimeException('db down'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('db down'));

        try {
            $this->createPublisher()->publish('Widget', 'pull', null, 5, 'john');
            $this->fail('An exception is expected');
        } catch (LocalizedException $e) {
            $this->assertSame(
                'The sync request could not be queued: The bulk action could not be created.',
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->savedOperations);
        $this->assertCount(1, $this->scheduled);
    }

    /**
     * The schedule lock is released after the request, also when it fails
     *
     * @return void
     */
    public function testScheduleLock(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->expects($this->exactly(2))->method('lock')
            ->with('sutunam_cms_data_sync_schedule', 10)
            ->willReturn(true);
        $this->lockManager->expects($this->exactly(2))->method('unlock')->with('sutunam_cms_data_sync_schedule');
        $publisher = $this->createPublisher();

        $publisher->publish('Page', 'pull', [1], 5, 'john');
        $this->scheduleResults = [false];
        try {
            $publisher->publish('Page', 'pull', [2], 5, 'john');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('could not be queued', $e->getMessage());
        }
    }

    /**
     * Another request being queued makes this one fail without queuing it
     *
     * @return void
     */
    public function testBusyScheduleLock(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->bulkManagement = $this->createBulkManagement(true);
        $this->bulkManagement->expects($this->never())->method('scheduleBulk');

        $this->expectException(StateException::class);
        $this->createPublisher()->publish('Page', 'pull', [1], 5, 'john');
    }

    /**
     * The description names the action, the number of items and the type
     *
     * @return void
     */
    public function testGetDescription(): void
    {
        $publisher = $this->createPublisher();

        $this->assertSame('CMS Data Sync - Pull all Page items', $publisher->getDescription('Page', 'pull', true, 0));
        $this->assertSame(
            'CMS Data Sync - Push 4 selected Widget item(s)',
            $publisher->getDescription('Widget', 'push', false, 4)
        );
    }

    /**
     * The consumer is run by cron unless cron_run is disabled or the consumers list does not include it
     *
     * @return void
     */
    public function testIsConsumerRunByCron(): void
    {
        $cases = [
            'default config' => [[], true],
            'cron_run disabled' => [['cron_consumers_runner/cron_run' => false], false],
            'cron_run enabled, all consumers' => [
                ['cron_consumers_runner/cron_run' => true, 'cron_consumers_runner/consumers' => []],
                true,
            ],
            'consumer listed' => [
                ['cron_consumers_runner/consumers' => ['product_action_attribute.update', 'sutunam.cms_data_sync']],
                true,
            ],
            'consumer not listed' => [
                ['cron_consumers_runner/consumers' => ['product_action_attribute.update']],
                false,
            ],
        ];
        foreach ($cases as $label => [$config, $expected]) {
            $deploymentConfig = $this->createStub(DeploymentConfig::class);
            $deploymentConfig->method('get')->willReturnCallback(static function ($key, $default = null) use ($config) {
                return array_key_exists($key, $config) ? $config[$key] : $default;
            });
            $this->deploymentConfig = $deploymentConfig;

            $this->assertSame($expected, $this->createPublisher()->isConsumerRunByCron(), $label);
        }
        $this->assertSame('sutunam.cms_data_sync', SyncPublisher::CONSUMER);
    }

    /**
     * An unreadable deployment config is logged and the consumer is assumed to run
     *
     * @return void
     */
    public function testIsConsumerRunByCronWhenConfigCannotBeRead(): void
    {
        $exceptions = [
            new FileSystemException(new Phrase('env.php not readable')),
            new RuntimeException(new Phrase('env.php broken')),
        ];
        foreach ($exceptions as $exception) {
            $this->setUp();
            $this->deploymentConfig->method('get')->willThrowException($exception);
            $this->logger = $this->createMock(LoggerInterface::class);
            $this->logger->expects($this->once())->method('warning')
                ->with($this->stringContains($exception->getMessage()));

            $this->assertTrue($this->createPublisher()->isConsumerRunByCron(), get_class($exception));
        }
    }
}
