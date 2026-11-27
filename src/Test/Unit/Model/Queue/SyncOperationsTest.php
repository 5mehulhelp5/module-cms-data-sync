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
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Queue\SyncOperations;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;

class SyncOperationsTest extends TestCase
{
    /**
     * @var AdapterInterface|MockObject
     */
    private $connection;

    /**
     * Conditions added to the select, as [condition, value]
     *
     * @var array<int, array{0: string, 1: mixed}>
     */
    private $where = [];

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * Create the collaborators
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->where = [];
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->connection = $this->createStub(AdapterInterface::class);
    }

    /**
     * Create the operations with the current connection
     *
     * @return SyncOperations
     */
    private function createOperations(): SyncOperations
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($condition, $value = null) use ($select) {
            $this->where[] = [$condition, $value];

            return $select;
        });
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('quoteIdentifier')->willReturnCallback(
            static function (string $name): string {
                return '`' . $name . '`';
            }
        );
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new SyncOperations($resourceConnection, new Json(), $this->logger);
    }

    /**
     * Create an operation of the CMS sync
     *
     * @return OperationInterface
     */
    private function createOperation(): OperationInterface
    {
        return new Operation($this->createStub(OperationStatusValidator::class), [
            OperationInterface::BULK_ID => 'uuid-1',
            OperationInterface::ID => 2,
            OperationInterface::TOPIC_NAME => SyncPublisher::TOPIC,
        ]);
    }

    /**
     * The open operations of the CMS sync topic give the "all" requests and the ids, by type and action
     *
     * @return void
     */
    public function testGetOpenRequests(): void
    {
        $this->connection->method('fetchCol')->willReturn([
            '{"type":"Page","action":"push","ids":[1,2],"all":true}',
            '{"type":"Page","action":"push","ids":[2,5],"all":false}',
            '{"type":"Block","action":"pull","ids":null,"all":true}',
            'not json',
            '{"type":"","action":"pull"}',
        ]);

        $requests = $this->createOperations()->getOpenRequests();

        $this->assertSame(['Page|push' => true, 'Block|pull' => true], $requests['all']);
        $this->assertSame(['Page|push' => [1 => true, 2 => true, 5 => true]], $requests['ids']);
        $this->assertContains(['o.topic_name = ?', SyncPublisher::TOPIC], $this->where);
        $this->assertContains(['o.status = ?', OperationInterface::STATUS_TYPE_OPEN], $this->where);
        // Measured from the last activity of the bulk: its start or the start of its last started operation
        $this->assertContains(
            [
                'b.start_time >= DATE_SUB(NOW(), INTERVAL ? SECOND) OR EXISTS (SELECT 1 FROM `magento_operation` AS s'
                . ' WHERE s.bulk_uuid = o.bulk_uuid AND s.started_at >= DATE_SUB(NOW(), INTERVAL ? SECOND))',
                SyncOperations::OPEN_TTL,
            ],
            $this->where
        );
    }

    /**
     * The data is encoded and decoded with its defaults
     *
     * @return void
     */
    public function testEncodeAndDecode(): void
    {
        $operations = $this->createOperations();

        $this->assertSame(
            [
                'type' => 'Widget',
                'action' => 'pull',
                'ids' => [3, 4],
                'all' => false,
                'admin_user' => '',
                'locale' => '',
            ],
            $operations->decode($operations->encode(['type' => 'Widget', 'action' => 'pull', 'ids' => ['3', 4]]))
        );
        $this->assertNull($operations->decode('[]'));
        $this->assertNull($operations->decode('{'));
    }

    /**
     * The result updates the open row of the operation, with the message cut to the column length
     *
     * @return void
     */
    public function testResultUpdatesTheRow(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->expects($this->once())->method('update')
            ->with(
                'magento_operation',
                [
                    'status' => OperationInterface::STATUS_TYPE_COMPLETE,
                    'error_code' => null,
                    'result_message' => str_repeat('a', 255),
                    'serialized_data' => '{"ids":[1]}',
                ],
                ['bulk_uuid = ?' => 'uuid-1', 'operation_key = ?' => 2]
            )
            ->willReturn(1);
        $this->connection->expects($this->never())->method('insert');

        $this->createOperations()->saveResult(
            $this->createOperation(),
            OperationInterface::STATUS_TYPE_COMPLETE,
            null,
            str_repeat('a', 300),
            '{"ids":[1]}'
        );
    }

    /**
     * A row deleted by Magento's retry is added again; an unchanged row is not duplicated
     *
     * @return void
     */
    public function testRowDeletedByTheRetryIsAddedAgain(): void
    {
        foreach (['deleted' => [false, 1], 'unchanged' => ['7', 0]] as $case => [$existingId, $inserts]) {
            $this->setUp();
            $this->connection = $this->createMock(AdapterInterface::class);
            $this->connection->method('update')->willReturn(0);
            $this->connection->method('fetchOne')->willReturn($existingId);
            $this->connection->expects($this->exactly($inserts))->method('insert')
                ->with('magento_operation', [
                    'status' => OperationInterface::STATUS_TYPE_RETRIABLY_FAILED,
                    'error_code' => 1,
                    'result_message' => 'failed: 1',
                    'serialized_data' => '{"ids":[3]}',
                    'bulk_uuid' => 'uuid-1',
                    'operation_key' => 2,
                    'topic_name' => SyncPublisher::TOPIC,
                ]);

            $this->createOperations()->saveResult(
                $this->createOperation(),
                OperationInterface::STATUS_TYPE_RETRIABLY_FAILED,
                1,
                'failed: 1',
                '{"ids":[3]}'
            );
            $this->assertContains(['operation_key = ?', 2], $this->where, $case);
        }
    }

    /**
     * A result that cannot be saved is logged
     *
     * @return void
     */
    public function testSaveFailureIsLogged(): void
    {
        $this->connection->method('update')->willThrowException(new \RuntimeException('db down'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')
            ->with('Cannot save the result of the CMS sync operation: db down');

        $this->createOperations()->saveResult(
            $this->createOperation(),
            OperationInterface::STATUS_TYPE_COMPLETE,
            null,
            'done',
            '{}'
        );
    }

    /**
     * The start of an operation is saved in started_at with the database time, compared by getOpenRequests()
     *
     * @return void
     */
    public function testMarkStartedSavesTheStartTime(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->expects($this->once())->method('update')
            ->with(
                'magento_operation',
                $this->callback(static function (array $bind): bool {
                    return array_keys($bind) === ['started_at']
                        && $bind['started_at'] instanceof Expression
                        && (string)$bind['started_at'] === 'NOW()';
                }),
                ['bulk_uuid = ?' => 'uuid-1', 'operation_key = ?' => 2]
            )
            ->willReturn(1);
        $this->connection->expects($this->never())->method('insert');

        $this->createOperations()->markStarted($this->createOperation());
    }

    /**
     * A start that cannot be saved is logged, and the sync goes on
     *
     * @return void
     */
    public function testMarkStartedFailureIsLogged(): void
    {
        $this->connection->method('update')->willThrowException(new \RuntimeException('db down'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')
            ->with('Cannot save the start of the CMS sync operation: db down');

        $this->createOperations()->markStarted($this->createOperation());
    }

    /**
     * Operation data that is not JSON is logged, then skipped
     *
     * @return void
     */
    public function testInvalidJsonIsLogged(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringStartsWith('CMS sync operation data is not valid JSON: '), ['data' => '{']);

        $this->assertNull($this->createOperations()->decode('{'));
    }
}
