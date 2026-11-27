<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model;

use Magento\Cms\Model\Page\IdentityMap as PageIdentityMap;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\SyncRunner;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

class SyncRunnerTest extends TestCase
{
    /**
     * @var ProcessorInterface
     */
    private $processor;

    /**
     * @var ItemSyncer
     */
    private $itemSyncer;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var array Results logged by the result logger double
     */
    private $logged = [];

    /**
     * @var ChangeDetector
     */
    private $changeDetector;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * @var StoreInterface
     */
    private $currentStore;

    /**
     * Default store view of the store manager, null when there is none
     *
     * @var StoreInterface|null
     */
    private $defaultStoreView;

    /**
     * @var string[] Calls that must happen in order: store switches and identity map clearing
     */
    private $events = [];

    /**
     * @var string Value of the "Overwrite Content" setting
     */
    private $overwrite = '1';

    /**
     * Create the default doubles
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->processor = $this->createStub(ProcessorInterface::class);
        $this->itemSyncer = $this->createStub(ItemSyncer::class);
        $this->resultLogger = $this->createStub(SyncResultLogger::class);
        $this->changeDetector = $this->createStub(ChangeDetector::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->currentStore = $this->createStub(StoreInterface::class);
        $this->currentStore->method('getId')->willReturn('1');
        $this->defaultStoreView = $this->createStub(StoreInterface::class);
        $this->defaultStoreView->method('getId')->willReturn('3');
        $this->events = [];
        $this->overwrite = '1';
    }

    /**
     * "Pull All" result counters and messages are normalized, the messages split into lines without markup
     *
     * @return void
     */
    public function testRunPullAllNormalizesResult(): void
    {
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())->method('pullAll')->willReturn([
            'total_create_success' => '2',
            'total_update_success' => 3,
            'total_skipped' => 1,
            'total_failed' => '4',
            'error_message' => "Pull Widget ID: 1 || Status: <b>Failed</b>.<br>Second<BR/>\nThird\r\n<br />  ",
            'notice_message' => '<p>Skip - Overwrite disabled</p>',
            'success_message' => 'ignored',
        ]);
        $this->processor->expects($this->never())->method('pushAll');

        $result = $this->createRunner(ApiHelper::CMS_TYPE_WIDGET)->run(
            ApiHelper::CMS_TYPE_WIDGET,
            ApiHelper::REQUEST_SYNC_TYPE_PULL
        );

        $this->assertSame([
            'created' => 2,
            'updated' => 3,
            'skipped' => 1,
            'failed' => 4,
            'failed_ids' => [],
            'errors' => ['Pull Widget ID: 1 || Status: Failed.', 'Second', 'Third'],
            'notices' => ['Skip - Overwrite disabled'],
        ], $result);
    }

    /**
     * "Push All" is called for a push, and a result without counters or messages gives zeros and no line
     *
     * @return void
     */
    public function testRunPushAllWithEmptyResult(): void
    {
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())->method('pushAll')->willReturn([]);
        $this->processor->expects($this->never())->method('pullAll');

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH
        );

        $this->assertSame(
            [
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'failed' => 0,
                'failed_ids' => [],
                'errors' => [],
                'notices' => [],
            ],
            $result
        );
    }

    /**
     * Each id is synced through the item syncer and counted by its status; its messages get an "ID" line
     *
     * @return void
     */
    public function testRunIdsCountsEachStatus(): void
    {
        $responses = [
            1 => ['success' => true, 'type' => 'created', 'error_message' => '', 'notice_message' => ''],
            2 => ['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => ''],
            3 => [
                'success' => true,
                'type' => '',
                'error_message' => '<b>Store fr</b> failed ',
                'notice_message' => '',
            ],
            4 => ['success' => true, 'type' => 'created', 'error_message' => 'Media failed', 'notice_message' => ''],
            5 => ['success' => false, 'type' => '', 'error_message' => '', 'notice_message' => 'Overwrite disabled'],
            6 => ['success' => false, 'type' => '', 'error_message' => 'Remote down', 'notice_message' => 'Retry'],
        ];
        $statuses = [
            1 => SyncResultLogger::STATUS_SYNCED,
            2 => SyncResultLogger::STATUS_SYNCED,
            3 => SyncResultLogger::STATUS_WARNING,
            4 => SyncResultLogger::STATUS_WARNING,
            5 => SyncResultLogger::STATUS_SKIPPED,
            6 => SyncResultLogger::STATUS_FAILED,
        ];
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->exactly(6))
            ->method('sync')
            ->willReturnCallback(function ($processor, $type, $action, $id) use ($responses) {
                $this->assertSame($this->processor, $processor);
                $this->assertSame(ApiHelper::CMS_TYPE_BLOCK, $type);
                $this->assertSame(ApiHelper::REQUEST_SYNC_TYPE_PUSH, $action);

                return $responses[$id] + ['id' => $id];
            });
        $this->resultLogger = $this->createMock(SyncResultLogger::class);
        $this->resultLogger->expects($this->once())->method('setRequestedBy')->with('john');
        $this->resultLogger->expects($this->exactly(6))
            ->method('getStatus')
            ->willReturnCallback(static function (array $response) use ($statuses) {
                return $statuses[$response['id']];
            });

        $result = $this->createRunner(ApiHelper::CMS_TYPE_BLOCK)->run(
            ApiHelper::CMS_TYPE_BLOCK,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2, 3, 4, 5, 6],
            'john'
        );

        $this->assertSame(2, $result['created'], 'synced or warning of type "created"');
        $this->assertSame(2, $result['updated'], 'synced or warning of another type');
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame([6], $result['failed_ids'], 'Only the failed item is synced again by a retry');
        $this->assertSame(['ID 3: Store fr failed', 'ID 4: Media failed', 'ID 6: Remote down'], $result['errors']);
        $this->assertSame(['ID 5: Overwrite disabled', 'ID 6: Retry'], $result['notices']);
    }

    /**
     * Mass Action pull without overwrite: as "Pull All", my existing items are skipped, not pulled
     *
     * @return void
     */
    public function testRunIdsPullSkipsItemsWhenOverwriteDisabled(): void
    {
        $this->overwrite = '0';
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->never())->method('sync');
        $logged = [];
        $this->resultLogger = $this->createStub(SyncResultLogger::class);
        $this->resultLogger->method('getStatus')->willReturn(SyncResultLogger::STATUS_SKIPPED);
        $this->resultLogger->method('logResult')->willReturnCallback(
            function (string $type, string $action, int $id, array $response) use (&$logged): void {
                $logged[] = [$type, $action, $id, $response['notice_message']];
            }
        );

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PULL,
            [7, 8]
        );

        $this->assertSame(0, $result['updated']);
        $this->assertSame(2, $result['skipped']);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['ID 7: Skip - Overwrite disabled', 'ID 8: Skip - Overwrite disabled'], $result['notices']);
        $this->assertSame([
            [ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PULL, 7, 'Skip - Overwrite disabled'],
            [ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PULL, 8, 'Skip - Overwrite disabled'],
        ], $logged);
    }

    /**
     * Mass Action push without my overwrite: the remote host decides, each item is pushed
     *
     * @return void
     */
    public function testRunIdsPushIgnoresMyOverwriteSetting(): void
    {
        $this->overwrite = '0';
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->exactly(2))->method('sync')->willReturn(
            ['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => '']
        );
        $this->resultLogger = $this->createStub(SyncResultLogger::class);
        $this->resultLogger->method('getStatus')->willReturn(SyncResultLogger::STATUS_SYNCED);

        $result = $this->createRunner(ApiHelper::CMS_TYPE_BLOCK)->run(
            ApiHelper::CMS_TYPE_BLOCK,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [7, 8]
        );

        $this->assertSame(2, $result['updated']);
        $this->assertSame(0, $result['skipped']);
    }

    /**
     * An empty list of ids syncs nothing, and does not run the whole type
     *
     * @return void
     */
    public function testRunEmptyIdsSyncsNothing(): void
    {
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->never())->method('pullAll');
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->never())->method('sync');

        $result = $this->createRunner(ApiHelper::CMS_TYPE_WIDGET)->run(
            ApiHelper::CMS_TYPE_WIDGET,
            ApiHelper::REQUEST_SYNC_TYPE_PULL,
            []
        );

        $this->assertSame(
            [
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'failed' => 0,
                'failed_ids' => [],
                'errors' => [],
                'notices' => [],
            ],
            $result
        );
    }

    /**
     * The caches of a previous run are dropped and the requesting admin is given to the result logger
     *
     * @return void
     */
    public function testRunResetsCachesAndRequestedBy(): void
    {
        $this->resultLogger = $this->createMock(SyncResultLogger::class);
        $this->resultLogger->expects($this->once())->method('setRequestedBy')->with('admin.user');
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('resetCache');
        $dataHelper = $this->createMock(DataHelper::class);
        $dataHelper->expects($this->once())->method('resetCache');
        $apiConnection = $this->createMock(ApiConnection::class);
        $apiConnection->expects($this->once())->method('resetRetryCount');
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())->method('pullAll')->willReturn([]);

        $this->createRunner(ApiHelper::CMS_TYPE_WIDGET, $apiHelper, $dataHelper, $apiConnection)->run(
            ApiHelper::CMS_TYPE_WIDGET,
            ApiHelper::REQUEST_SYNC_TYPE_PULL,
            null,
            'admin.user'
        );
    }

    /**
     * The run uses the default store view, as an admin request does (so the same website settings and base URL),
     * then restores the current store and clears the page identity map
     *
     * @return void
     */
    public function testRunSwitchesToDefaultStoreViewAndRestoresIt(): void
    {
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())->method('pushAll')->willReturnCallback(function () {
            $this->events[] = 'pushAll';

            return [];
        });

        $this->createRunner(ApiHelper::CMS_TYPE_PAGE)->run(ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PUSH);

        $this->assertSame(
            ['setCurrentStore:3', 'pushAll', 'setCurrentStore:1', 'clear'],
            $this->events
        );
    }

    /**
     * Without a default store view (no store view yet), the run keeps the current store
     *
     * @return void
     */
    public function testRunWithoutDefaultStoreViewKeepsTheCurrentStore(): void
    {
        $this->defaultStoreView = null;
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())->method('pushAll')->willReturnCallback(function () {
            $this->events[] = 'pushAll';

            return [];
        });

        $this->createRunner(ApiHelper::CMS_TYPE_PAGE)->run(ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PUSH);

        $this->assertSame(['pushAll', 'setCurrentStore:1', 'clear'], $this->events);
    }

    /**
     * The current store is restored and the identity map cleared even when the processor stops the run
     *
     * @return void
     */
    public function testRunRestoresStoreOnException(): void
    {
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())
            ->method('pullAll')
            ->willThrowException(new \RuntimeException('Remote host unreachable'));

        try {
            $this->createRunner(ApiHelper::CMS_TYPE_BLOCK)->run(
                ApiHelper::CMS_TYPE_BLOCK,
                ApiHelper::REQUEST_SYNC_TYPE_PULL
            );
            $this->fail('The exception of the processor is thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('Remote host unreachable', $e->getMessage());
        }

        $this->assertSame(
            ['setCurrentStore:3', 'setCurrentStore:1', 'clear'],
            $this->events
        );
    }

    /**
     * Push All batch: the item whose hash equals the remote one is skipped, not synced, not retried
     *
     * @return void
     */
    public function testPushSkipsUnchangedItems(): void
    {
        $this->enableChangeDetection(ApiHelper::CMS_TYPE_PAGE, [1 => 'same', 2 => 'new'], [1 => 'home', 2 => 'about']);
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('getDataByIdentifiers')
            ->with(ApiHelper::CMS_TYPE_PAGE, ['home', 'about'])
            ->willReturn(['home' => [['sync_hash' => 'same']], 'about' => [['sync_hash' => 'old']]]);
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->once())->method('sync')
            ->with($this->processor, ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PUSH, 2)
            ->willReturn(['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => '']);
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2]
        );

        $this->assertSame(1, $result['updated']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([], $result['failed_ids']);
        $this->assertSame(['ID 1: Skip - Unchanged'], $result['notices']);
        $this->assertSame(
            [[ApiHelper::CMS_TYPE_PAGE, ApiHelper::REQUEST_SYNC_TYPE_PUSH, 1, 'Skip - Unchanged']],
            $this->logged
        );
    }

    /**
     * An unchanged item is synced when an earlier item of the batch with the same identifier was synced: its push
     * may have changed the remote item (remote item of "All Store Views"), so the comparison made before is stale
     *
     * @return void
     */
    public function testUnchangedItemIsSyncedAfterAnItemOfTheSameIdentifier(): void
    {
        $this->enableChangeDetection(
            ApiHelper::CMS_TYPE_PAGE,
            [1 => 'c1', 2 => 'c2', 3 => 'c0', 4 => 'same'],
            [1 => 'home', 2 => 'home', 3 => 'home', 4 => 'about']
        );
        $apiHelper = $this->createStub(ApiHelper::class);
        $apiHelper->method('getDataByIdentifiers')
            ->willReturn(['home' => [['sync_hash' => 'c0']], 'about' => [['sync_hash' => 'same']]]);
        $synced = [];
        $this->itemSyncer = $this->createStub(ItemSyncer::class);
        $this->itemSyncer->method('sync')->willReturnCallback(
            function ($processor, $type, $action, $id) use (&$synced): array {
                $synced[] = (int)$id;

                return ['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => ''];
            }
        );
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2, 3, 4]
        );

        $this->assertSame([1, 2, 3], $synced, 'item 3 is pushed again after items 1 and 2 of the same identifier');
        $this->assertSame(3, $result['updated']);
        $this->assertSame(['ID 4: Skip - Unchanged'], $result['notices']);
    }

    /**
     * Mass Action pull (overwrite enabled): the unchanged item is skipped as well
     *
     * @return void
     */
    public function testMassActionPullSkipsUnchangedItems(): void
    {
        $this->enableChangeDetection(ApiHelper::CMS_TYPE_BLOCK, [5 => 'same', 6 => 'x'], [5 => 'b5', 6 => 'b6']);
        $apiHelper = $this->createStub(ApiHelper::class);
        $apiHelper->method('getDataByIdentifiers')->willReturn(
            ['b5' => [['sync_hash' => 'same']], 'b6' => [['sync_hash' => 'other']]]
        );
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->once())->method('sync')
            ->with($this->processor, ApiHelper::CMS_TYPE_BLOCK, ApiHelper::REQUEST_SYNC_TYPE_PULL, 6)
            ->willReturn(['success' => true, 'type' => 'created', 'error_message' => '', 'notice_message' => '']);
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_BLOCK, $apiHelper)->run(
            ApiHelper::CMS_TYPE_BLOCK,
            ApiHelper::REQUEST_SYNC_TYPE_PULL,
            [5, 6]
        );

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame([], $result['failed_ids']);
    }

    /**
     * Remote list unavailable (null): no item is skipped, every item syncs as today
     *
     * @return void
     */
    public function testRemoteListUnavailableSyncsEveryItem(): void
    {
        $this->enableChangeDetection(ApiHelper::CMS_TYPE_PAGE, [1 => 'same', 2 => 'same'], [1 => 'a', 2 => 'b']);
        $apiHelper = $this->createStub(ApiHelper::class);
        $apiHelper->method('getDataByIdentifiers')->willReturn(null);
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->exactly(2))->method('sync')
            ->willReturn(['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => '']);
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2]
        );

        $this->assertSame(2, $result['updated']);
        $this->assertSame(0, $result['skipped']);
    }

    /**
     * A remote item without hash (older remote version) is never skipped
     *
     * @return void
     */
    public function testRemoteWithoutHashSyncsEveryItem(): void
    {
        $this->enableChangeDetection(ApiHelper::CMS_TYPE_PAGE, [1 => 'same', 2 => null], [1 => 'a', 2 => 'b']);
        $apiHelper = $this->createStub(ApiHelper::class);
        $apiHelper->method('getDataByIdentifiers')->willReturn(
            ['a' => [['identifier' => 'a']], 'b' => [['sync_hash' => 'whatever']]]
        );
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->exactly(2))->method('sync')
            ->willReturn(['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => '']);
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2]
        );

        $this->assertSame(2, $result['updated']);
        $this->assertSame(0, $result['skipped']);
    }

    /**
     * Disabled: no local read and no remote list request
     *
     * @return void
     */
    public function testDisabledDoesNotRequestRemoteList(): void
    {
        $this->changeDetector = $this->createMock(ChangeDetector::class);
        $this->changeDetector->method('isEnabled')->willReturn(false);
        $this->changeDetector->expects($this->never())->method('getLocalHashes');
        $this->changeDetector->expects($this->never())->method('getLocalIdentifiers');
        $this->changeDetector->expects($this->never())->method('isUnchanged');
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->never())->method('getDataByIdentifiers');
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->exactly(2))->method('sync')
            ->willReturn(['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => '']);
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2]
        );

        $this->assertSame(2, $result['updated']);
    }

    /**
     * Pull with overwrite disabled keeps its own skip notice, before the unchanged check
     *
     * @return void
     */
    public function testOverwriteDisabledPullStillSkippedAsBefore(): void
    {
        $this->overwrite = '0';
        $this->enableChangeDetection(ApiHelper::CMS_TYPE_PAGE, [1 => 'same'], [1 => 'a']);
        $this->changeDetector->expects($this->never())->method('getLocalHashes');
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->never())->method('getDataByIdentifiers');
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->never())->method('sync');
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PULL,
            [1]
        );

        $this->assertSame(1, $result['skipped']);
        $this->assertSame(['ID 1: Skip - Overwrite disabled'], $result['notices']);
    }

    /**
     * A failure of the hash pipeline never fails the sync: nothing is skipped and the failure is logged
     *
     * @return void
     */
    public function testHashFailureSkipsNothingAndIsLogged(): void
    {
        $this->changeDetector = $this->createStub(ChangeDetector::class);
        $this->changeDetector->method('isEnabled')->willReturn(true);
        $this->changeDetector->method('getLocalHashes')->willThrowException(new \RuntimeException('Connection lost'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === ApiHelper::CMS_TYPE_PAGE && $context['ids'] === 2
                    && $context['exception'] === 'Connection lost';
            })
        );
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $this->itemSyncer->expects($this->exactly(2))->method('sync')->willReturn(
            ['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => '']
        );
        $this->stubStatusAndLog();

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $this->createStub(ApiHelper::class))->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PUSH,
            [1, 2]
        );

        $this->assertSame(0, $result['skipped']);
        $this->assertSame(2, $result['updated']);
    }

    /**
     * "Pull All" (no ids) does not use the batch lookup
     *
     * @return void
     */
    public function testPullAllPathUnchanged(): void
    {
        $this->changeDetector = $this->createMock(ChangeDetector::class);
        $this->changeDetector->expects($this->never())->method('isEnabled');
        $this->changeDetector->expects($this->never())->method('getLocalHashes');
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->never())->method('getDataByIdentifiers');
        $this->processor = $this->createMock(ProcessorInterface::class);
        $this->processor->expects($this->once())->method('pullAll')->willReturn(['total_skipped' => 3]);

        $result = $this->createRunner(ApiHelper::CMS_TYPE_PAGE, $apiHelper)->run(
            ApiHelper::CMS_TYPE_PAGE,
            ApiHelper::REQUEST_SYNC_TYPE_PULL
        );

        $this->assertSame(3, $result['skipped']);
    }

    /**
     * Change detector enabled, with the local hashes and identifiers of the items; the hashes are compared
     * as the real detector does (equal non-empty hashes)
     *
     * @param string $type
     * @param array<int, string|null> $hashes
     * @param array<int, string> $identifiers
     * @return void
     */
    private function enableChangeDetection(string $type, array $hashes, array $identifiers): void
    {
        $this->changeDetector = $this->createMock(ChangeDetector::class);
        $this->changeDetector->method('isEnabled')->willReturn(true);
        $this->changeDetector->method('getLocalHashes')->with($type, array_keys($hashes))->willReturn($hashes);
        $this->changeDetector->method('getLocalIdentifiers')->with($type, array_keys($hashes))
            ->willReturn($identifiers);
        $this->changeDetector->method('isUnchanged')->willReturnCallback(
            static function (?string $localHash, array $remoteItems): bool {
                foreach ($remoteItems as $item) {
                    if ($localHash !== null && ($item['sync_hash'] ?? null) === $localHash) {
                        return true;
                    }
                }

                return false;
            }
        );
    }

    /**
     * Result logger doubles: the status as the real one (skipped for a notice only), the logged results kept
     *
     * @return void
     */
    private function stubStatusAndLog(): void
    {
        $this->logged = [];
        $this->resultLogger = $this->createStub(SyncResultLogger::class);
        $this->resultLogger->method('getStatus')->willReturnCallback(static function (array $response): string {
            if ($response['success']) {
                return SyncResultLogger::STATUS_SYNCED;
            }

            return $response['notice_message'] !== '' && $response['error_message'] === ''
                ? SyncResultLogger::STATUS_SKIPPED
                : SyncResultLogger::STATUS_FAILED;
        });
        $this->resultLogger->method('logResult')->willReturnCallback(
            function (string $type, string $action, int $id, array $response): void {
                $this->logged[] = [$type, $action, $id, $response['notice_message']];
            }
        );
    }

    /**
     * Create the runner, whose processor factory gives the processor of the expected CMS type
     *
     * @param string $type
     * @param ApiHelper|null $apiHelper
     * @param DataHelper|null $dataHelper
     * @param ApiConnection|null $apiConnection
     * @return SyncRunner
     */
    private function createRunner(
        string $type,
        ?ApiHelper $apiHelper = null,
        ?DataHelper $dataHelper = null,
        ?ApiConnection $apiConnection = null
    ): SyncRunner {
        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->expects($this->once())
            ->method('create')
            ->with($type, [])
            ->willReturn($this->processor);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->currentStore);
        $storeManager->method('getDefaultStoreView')->willReturn($this->defaultStoreView);
        $storeManager->method('setCurrentStore')->willReturnCallback(function ($store) {
            $this->events[] = 'setCurrentStore:' . var_export($store, true);
        });
        $identityMap = $this->createStub(PageIdentityMap::class);
        $identityMap->method('clear')->willReturnCallback(function () {
            $this->events[] = 'clear';
        });

        return new SyncRunner(
            $processorFactory,
            $apiHelper ?? $this->createStub(ApiHelper::class),
            $apiConnection ?? $this->createStub(ApiConnection::class),
            $dataHelper ?? $this->createStub(DataHelper::class),
            $storeManager,
            $identityMap,
            $this->resultLogger,
            $this->itemSyncer,
            $this->createConfiguredStub(ConfigHelper::class, ['isOverwrite' => $this->overwrite]),
            $this->changeDetector,
            $this->logger
        );
    }
}
