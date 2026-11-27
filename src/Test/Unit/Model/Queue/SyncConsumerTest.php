<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Queue;

use Magento\AsynchronousOperations\Api\Data\OperationInterface;
use Magento\AsynchronousOperations\Model\Operation;
use Magento\AsynchronousOperations\Model\OperationStatusValidator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\Renderer\Placeholder;
use Magento\Framework\Phrase\RendererInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\TranslateInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Queue\SyncConsumer;
use Sutunam\CmsDataSync\Model\Queue\SyncOperations;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\Queue\SyncResultLines;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Sutunam\CmsDataSync\Model\SyncRunner;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class SyncConsumerTest extends TestCase
{
    private const BLOCK_LOCK = 'sutunam_cms_data_sync_block';

    /**
     * Saved results, as [status, error code, message, decoded data]
     *
     * @var array<int, array{0: int, 1: int|null, 2: string, 3: array|null}>
     */
    private $results = [];

    /**
     * Locks that cannot be acquired
     *
     * @var string[]
     */
    private $refusedLocks = [];

    /**
     * Lock calls, as [method, name]
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private $lockCalls = [];

    /**
     * Operations whose start was saved, as "bulk uuid/operation key"
     *
     * @var string[]
     */
    private $startedOperations = [];

    /**
     * @var SyncRunner|MockObject
     */
    private $syncRunner;

    /**
     * @var SyncResultLogger|MockObject
     */
    private $resultLogger;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var TranslateInterface|MockObject
     */
    private $translate;

    /**
     * @var RendererInterface
     */
    private $phraseRenderer;

    /**
     * Phrase renderer before the test, restored after it
     *
     * @var RendererInterface
     */
    private $originalRenderer;

    /**
     * Create the collaborators
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->originalRenderer = Phrase::getRenderer();
        $this->results = [];
        $this->refusedLocks = [];
        $this->lockCalls = [];
        $this->startedOperations = [];
        $this->syncRunner = $this->createStub(SyncRunner::class);
        $this->resultLogger = $this->createStub(SyncResultLogger::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->translate = $this->createStub(TranslateInterface::class);
        $this->phraseRenderer = $this->createStub(RendererInterface::class);
    }

    /**
     * Restore the global phrase renderer changed by the locale emulation
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Phrase::setRenderer($this->originalRenderer);
    }

    /**
     * Create the consumer; the operations encode/decode for real and record the saved results
     *
     * @return SyncConsumer
     */
    private function createConsumer(): SyncConsumer
    {
        $publisher = $this->createStub(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturnCallback(static function ($type, $action): bool {
            return in_array($type, ['Page', 'Block', 'Widget'], true) && in_array($action, ['pull', 'push'], true);
        });

        $realOperations = new SyncOperations(
            $this->createStub(ResourceConnection::class),
            new Json(),
            $this->createStub(LoggerInterface::class)
        );
        $syncOperations = $this->createStub(SyncOperations::class);
        $syncOperations->method('decode')->willReturnCallback([$realOperations, 'decode']);
        $syncOperations->method('encode')->willReturnCallback([$realOperations, 'encode']);
        $syncOperations->method('saveResult')->willReturnCallback(
            function ($operation, int $status, ?int $errorCode, string $message, string $data) use ($realOperations) {
                $this->results[] = [$status, $errorCode, $message, $realOperations->decode($data)];
            }
        );

        $syncOperations->method('markStarted')->willReturnCallback(function ($operation): void {
            $this->startedOperations[] = $operation->getBulkUuid() . '/' . $operation->getId();
        });

        $lockManager = $this->createStub(LockManagerInterface::class);
        $lockManager->method('lock')->willReturnCallback(function (string $name): bool {
            $this->lockCalls[] = ['lock', $name];

            return !in_array($name, $this->refusedLocks, true);
        });
        $lockManager->method('unlock')->willReturnCallback(function (string $name): bool {
            $this->lockCalls[] = ['unlock', $name];

            return true;
        });

        return new SyncConsumer(
            $this->syncRunner,
            $publisher,
            $syncOperations,
            $lockManager,
            $this->translate,
            $this->phraseRenderer,
            $this->resultLogger,
            $this->logger,
            new SyncResultLines()
        );
    }

    /**
     * Create an operation of a request
     *
     * @param array $request overrides of the default request
     * @return OperationInterface
     */
    private function createOperation(array $request = []): OperationInterface
    {
        $data = array_merge([
            'type' => 'Block',
            'action' => 'push',
            'ids' => [1, 2, 3],
            'all' => false,
            'admin_user' => 'john',
            'locale' => '',
        ], $request);

        return $this->createRawOperation((string)json_encode($data));
    }

    /**
     * Create an operation with the given serialized data
     *
     * @param string $serializedData
     * @return OperationInterface
     */
    private function createRawOperation(string $serializedData): OperationInterface
    {
        return new Operation($this->createStub(OperationStatusValidator::class), [
            OperationInterface::BULK_ID => 'uuid-1',
            OperationInterface::ID => 0,
            OperationInterface::TOPIC_NAME => SyncPublisher::TOPIC,
            OperationInterface::SERIALIZED_DATA => $serializedData,
            OperationInterface::STATUS => OperationInterface::STATUS_TYPE_OPEN,
        ]);
    }

    /**
     * Build a run result
     *
     * @param array $values
     * @return array
     */
    private function createResult(array $values = []): array
    {
        return array_merge([
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'failed_ids' => [],
            'errors' => [],
            'notices' => [],
        ], $values);
    }

    /**
     * Data that is not a CMS sync request is saved as not retriable, without running anything
     *
     * @return void
     */
    public function testInvalidOperationIsNotRetriable(): void
    {
        $this->syncRunner = $this->createMock(SyncRunner::class);
        $this->syncRunner->expects($this->never())->method('run');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->exactly(2))->method('error')->with('Invalid CMS sync operation');
        $consumer = $this->createConsumer();

        $consumer->process($this->createRawOperation('{not json'));
        $consumer->process($this->createOperation(['type' => 'Product']));

        $this->assertCount(2, $this->results);
        foreach ($this->results as $result) {
            $this->assertSame(OperationInterface::STATUS_TYPE_NOT_RETRIABLY_FAILED, $result[0]);
            $this->assertNull($result[1]);
            $this->assertSame('Invalid CMS sync operation', $result[2]);
        }
        $this->assertSame([], $this->lockCalls);
    }

    /**
     * A successful run is complete, with its counts, and the type lock is released
     *
     * @return void
     */
    public function testSuccessfulRunIsComplete(): void
    {
        $this->syncRunner = $this->createMock(SyncRunner::class);
        $this->syncRunner->expects($this->once())->method('run')
            ->with('Block', 'push', [1, 2, 3], 'john')
            ->willReturn($this->createResult(['created' => 1, 'updated' => 2]));
        $this->resultLogger = $this->createMock(SyncResultLogger::class);
        $this->resultLogger->expects($this->once())->method('setRequestedBy')->with('john');

        $this->createConsumer()->process($this->createOperation());

        $this->assertCount(1, $this->results);
        [$status, $errorCode, $message, $data] = $this->results[0];
        $this->assertSame(OperationInterface::STATUS_TYPE_COMPLETE, $status);
        $this->assertNull($errorCode);
        $this->assertStringStartsWith('Created: 1, updated: 2, skipped: 0, failed: 0. Duration: ', $message);
        $this->assertSame([1, 2, 3], $data['ids'], 'The data of a complete operation is kept');
        $this->assertSame([['lock', self::BLOCK_LOCK], ['unlock', self::BLOCK_LOCK]], $this->lockCalls);
        $this->assertCount(1, $this->startedOperations, 'The start of a running operation is saved');
    }

    /**
     * Failed items make the operation retriable with only them, and their lines are grouped
     *
     * @return void
     */
    public function testFailedItemsAreKeptForTheRetry(): void
    {
        $this->syncRunner->method('run')->willReturn($this->createResult([
            'updated' => 1,
            'failed' => 2,
            'failed_ids' => [2, 3],
            'errors' => ['ID 2: Remote host down', 'ID 3: Remote host down'],
        ]));

        $this->createConsumer()->process($this->createOperation(['all' => true]));

        [$status, $errorCode, $message, $data] = $this->results[0];
        $this->assertSame(OperationInterface::STATUS_TYPE_RETRIABLY_FAILED, $status);
        $this->assertSame(SyncConsumer::ERROR_ITEMS_FAILED, $errorCode);
        $this->assertStringContainsString('failed: 2.', $message);
        $this->assertStringContainsString(' | Remote host down (2 items, IDs: 2, 3)', $message);
        $this->assertSame([2, 3], $data['ids']);
        $this->assertTrue($data['all'], 'The "all" mark stays: the same "Sync All" is refused while the retry is open');
        $this->assertSame('john', $data['admin_user']);
    }

    /**
     * An item synced with a warning (an error line without a failed item) is complete
     *
     * @return void
     */
    public function testWarningAloneIsComplete(): void
    {
        $this->syncRunner->method('run')->willReturn($this->createResult([
            'updated' => 3,
            'errors' => ['ID 1: one remote store view failed'],
            'notices' => ['ID 2: Skip - Overwrite disabled'],
        ]));

        $this->createConsumer()->process($this->createOperation());

        $this->assertSame(OperationInterface::STATUS_TYPE_COMPLETE, $this->results[0][0]);
        $this->assertStringContainsString('ID 1: one remote store view failed', $this->results[0][2]);
    }

    /**
     * "Pull all" with failed items or a run-level error is retriable as a whole
     *
     * @return void
     */
    public function testPullAllErrorsAreRetriable(): void
    {
        $cases = [
            'failed items' => [
                $this->createResult(['failed' => 1, 'errors' => ['Pull Block - Create failed: no']]),
                SyncConsumer::ERROR_ITEMS_FAILED,
            ],
            'remote list not fetched' => [
                $this->createResult(['errors' => ['Cannot get the blocks from remote host DEV']]),
                SyncConsumer::ERROR_RUN_FAILED,
            ],
        ];
        foreach ($cases as $label => [$result, $expectedCode]) {
            $this->setUp();
            $this->syncRunner->method('run')->willReturn($result);

            $this->createConsumer()->process($this->createOperation(['action' => 'pull', 'ids' => null]));

            $this->assertSame(OperationInterface::STATUS_TYPE_RETRIABLY_FAILED, $this->results[0][0], $label);
            $this->assertSame($expectedCode, $this->results[0][1], $label);
            $this->assertNull($this->results[0][3]['ids'], $label);
        }
    }

    /**
     * "Pull all" with notices only is complete
     *
     * @return void
     */
    public function testPullAllNoticesAreComplete(): void
    {
        $this->syncRunner->method('run')->willReturn($this->createResult([
            'updated' => 40,
            'skipped' => 2,
            'notices' => ['Pull Block - ID: 4, Status: Skip - Overwrite disabled'],
        ]));

        $this->createConsumer()->process($this->createOperation(['action' => 'pull', 'ids' => null]));

        $this->assertSame(OperationInterface::STATUS_TYPE_COMPLETE, $this->results[0][0]);
    }

    /**
     * A run that throws is retriable, its items are logged as failed and the lock is released
     *
     * @return void
     */
    public function testCrashedRunIsRetriable(): void
    {
        $this->syncRunner->method('run')->willThrowException(new \TypeError('Bad value'));
        $this->resultLogger = $this->createMock(SyncResultLogger::class);
        $this->resultLogger->expects($this->once())->method('logRequestFailed')
            ->with('Block', 'push', [1, 2, 3], 'Bad value');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('critical')
            ->with($this->stringContains('stopped: Bad value'));

        $this->createConsumer()->process($this->createOperation());

        [$status, $errorCode, $message, $data] = $this->results[0];
        $this->assertSame(OperationInterface::STATUS_TYPE_RETRIABLY_FAILED, $status);
        $this->assertSame(SyncConsumer::ERROR_RUN_FAILED, $errorCode);
        $this->assertSame('The sync stopped with an error: Bad value', $message);
        $this->assertSame([1, 2, 3], $data['ids']);
        $this->assertSame([['lock', self::BLOCK_LOCK], ['unlock', self::BLOCK_LOCK]], $this->lockCalls);
    }

    /**
     * Another sync of the same type running makes the operation retriable without running it
     *
     * @return void
     */
    public function testBusyTypeIsRetriable(): void
    {
        $this->refusedLocks = [self::BLOCK_LOCK];
        $this->syncRunner = $this->createMock(SyncRunner::class);
        $this->syncRunner->expects($this->never())->method('run');
        $this->resultLogger = $this->createMock(SyncResultLogger::class);
        $this->resultLogger->expects($this->once())->method('logRequestFailed')
            ->with('Block', 'push', [1, 2, 3], $this->stringContains('another sync of the same CMS type'));

        $this->createConsumer()->process($this->createOperation());

        $this->assertSame(OperationInterface::STATUS_TYPE_RETRIABLY_FAILED, $this->results[0][0]);
        $this->assertSame(SyncConsumer::ERROR_BUSY, $this->results[0][1]);
        $this->assertSame([['lock', self::BLOCK_LOCK]], $this->lockCalls, 'A lock not acquired is not released');
        $this->assertSame([], $this->startedOperations, 'An operation that does not run is not started');
    }

    /**
     * A message longer than the column ends with a pointer to the log
     *
     * @return void
     */
    public function testLongMessageIsCut(): void
    {
        $errors = [];
        for ($id = 1; $id <= 20; $id++) {
            $errors[] = 'ID ' . $id . ': ' . str_repeat('reason ' . $id . ' ', 5);
        }
        $this->syncRunner->method('run')->willReturn($this->createResult([
            'failed' => 20,
            'failed_ids' => range(1, 20),
            'errors' => $errors,
        ]));

        $this->createConsumer()->process($this->createOperation(['ids' => range(1, 20)]));

        $message = $this->results[0][2];
        $this->assertSame(SyncOperations::MAX_MESSAGE_LENGTH, mb_strlen($message));
        $this->assertStringEndsWith(' ... (var/log/cms-sync.log)', $message);
    }

    /**
     * Messages dropped beyond the maximum number of lines are counted in the summary, which the cut keeps
     *
     * @return void
     */
    public function testDroppedMessagesAreCounted(): void
    {
        $errors = [];
        for ($id = 1; $id <= SyncResultLines::MAX_GROUPS + 5; $id++) {
            $errors[] = 'ID ' . $id . ': reason ' . $id;
        }
        $this->syncRunner->method('run')->willReturn($this->createResult([
            'failed' => count($errors),
            'failed_ids' => range(1, count($errors)),
            'errors' => $errors,
        ]));

        $this->createConsumer()->process($this->createOperation(['ids' => range(1, count($errors))]));

        $this->assertMatchesRegularExpression(
            '#Duration: \\d+ s\\. 5 more messages are only in var/log/cms-sync\\.log\\.#',
            $this->results[0][2]
        );
    }

    /**
     * Without dropped messages, the summary has no such note
     *
     * @return void
     */
    public function testNoDroppedMessageNote(): void
    {
        $this->syncRunner->method('run')->willReturn($this->createResult([
            'failed' => 1,
            'failed_ids' => [1],
            'errors' => ['ID 1: reason'],
        ]));

        $this->createConsumer()->process($this->createOperation());

        $this->assertStringNotContainsString('more messages', $this->results[0][2]);
    }

    /**
     * The result message is in the language of the admin who queued the request
     *
     * @return void
     */
    public function testLocaleOfTheRequestingAdmin(): void
    {
        $this->translate = $this->createMock(TranslateInterface::class);
        $this->translate->expects($this->once())->method('setLocale')->with('fr_FR')->willReturnSelf();
        $this->translate->expects($this->once())->method('loadData')->with('adminhtml')->willReturnSelf();
        $this->phraseRenderer = $this->createStub(RendererInterface::class);
        $this->phraseRenderer->method('render')->willReturnCallback(static function (array $source, array $args) {
            return '[fr] ' . (new Placeholder())->render($source, $args);
        });
        $this->syncRunner->method('run')->willReturn($this->createResult());

        $this->createConsumer()->process($this->createOperation(['locale' => 'fr_FR']));

        $this->assertSame($this->phraseRenderer, Phrase::getRenderer());
        $this->assertStringStartsWith('[fr] ', $this->results[0][2]);
    }

    /**
     * Without a locale, no translation is loaded
     *
     * @return void
     */
    public function testNoLocale(): void
    {
        $this->translate = $this->createMock(TranslateInterface::class);
        $this->translate->expects($this->never())->method('setLocale');
        $this->syncRunner->method('run')->willReturn($this->createResult());

        $this->createConsumer()->process($this->createOperation());

        $this->assertSame($this->originalRenderer, Phrase::getRenderer());
        $this->assertCount(1, $this->results);
    }

    /**
     * Translations that cannot be loaded are logged, and the operation still runs
     *
     * @return void
     */
    public function testTranslationFailureIsLogged(): void
    {
        $this->translate = $this->createStub(TranslateInterface::class);
        $this->translate->method('setLocale')->willThrowException(new \RuntimeException('no dictionary'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('warning')
            ->with('Cannot load the translations of fr_FR: no dictionary');
        $this->syncRunner->method('run')->willReturn($this->createResult(['updated' => 3]));

        $this->createConsumer()->process($this->createOperation(['locale' => 'fr_FR']));

        $this->assertSame(OperationInterface::STATUS_TYPE_COMPLETE, $this->results[0][0]);
    }
}
