<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Queue;

use Magento\AsynchronousOperations\Api\Data\OperationInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

/**
 * Bulk operations of the CMS sync in the magento_operation table
 *
 * The operations are saved as "open" when the request is queued (see SyncPublisher), so that a request already
 * queued is known. Magento's retry deletes the failed operations and queues them again: their result is then
 * saved as a new row.
 */
class SyncOperations
{
    /**
     * An operation still open after this time (seconds) is taken as lost, e.g. its consumer was stopped.
     * It is measured from the last activity of its bulk: the start of the bulk or of its last started operation,
     * so the operations still waiting in a long bulk that is running are not taken as lost.
     */
    public const OPEN_TTL = 10800;

    /**
     * Length of the result_message column
     */
    public const MAX_MESSAGE_LENGTH = 255;

    private const OPERATION_TABLE = 'magento_operation';

    private const BULK_TABLE = 'magento_bulk';

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param ResourceConnection $resourceConnection
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(ResourceConnection $resourceConnection, Json $json, LoggerInterface $logger)
    {
        $this->resourceConnection = $resourceConnection;
        $this->json = $json;
        $this->logger = $logger;
    }

    /**
     * Get the requests of the open operations: "all" by "Type|action", and the ids by "Type|action"
     *
     * @return array{all: array<string, bool>, ids: array<string, array<int, bool>>}
     */
    public function getOpenRequests(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $operationTable = $this->resourceConnection->getTableName(self::OPERATION_TABLE);
        $select = $connection->select()
            ->from(['o' => $operationTable], ['serialized_data'])
            ->join(
                ['b' => $this->resourceConnection->getTableName(self::BULK_TABLE)],
                'b.uuid = o.bulk_uuid',
                []
            )
            ->where('o.topic_name = ?', SyncPublisher::TOPIC)
            ->where('o.status = ?', OperationInterface::STATUS_TYPE_OPEN)
            ->where(
                'b.start_time >= DATE_SUB(NOW(), INTERVAL ? SECOND) OR EXISTS (SELECT 1 FROM '
                . $connection->quoteIdentifier($operationTable) . ' AS s WHERE s.bulk_uuid = o.bulk_uuid'
                . ' AND s.started_at >= DATE_SUB(NOW(), INTERVAL ? SECOND))',
                self::OPEN_TTL
            );

        $requests = ['all' => [], 'ids' => []];
        foreach ($connection->fetchCol($select) as $serializedData) {
            $data = $this->decode((string)$serializedData);
            if ($data === null) {
                continue;
            }
            $key = $data['type'] . '|' . $data['action'];
            if ($data['all']) {
                $requests['all'][$key] = true;
            }
            foreach ($data['ids'] ?? [] as $id) {
                $requests['ids'][$key][$id] = true;
            }
        }

        return $requests;
    }

    /**
     * Decode the data of an operation
     *
     * @param string $serializedData
     * @return array{type: string, action: string, ids: int[]|null, all: bool, admin_user: string,
     *     locale: string}|null null when it is not a CMS sync request
     */
    public function decode(string $serializedData): ?array
    {
        try {
            $data = $this->json->unserialize($serializedData);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('CMS sync operation data is not valid JSON: ' . $e->getMessage(), [
                'data' => mb_substr($serializedData, 0, self::MAX_MESSAGE_LENGTH),
            ]);
            return null;
        }
        if (!is_array($data) || empty($data['type']) || empty($data['action'])) {
            return null;
        }

        return [
            'type' => (string)$data['type'],
            'action' => (string)$data['action'],
            'ids' => isset($data['ids']) && is_array($data['ids']) ? array_map('intval', $data['ids']) : null,
            'all' => !empty($data['all']),
            'admin_user' => (string)($data['admin_user'] ?? ''),
            'locale' => (string)($data['locale'] ?? ''),
        ];
    }

    /**
     * Encode the data of an operation
     *
     * @param array $data
     * @return string
     */
    public function encode(array $data): string
    {
        return (string)$this->json->serialize($data);
    }

    /**
     * Record the start of an operation in its "started_at" column
     *
     * The consumer of the CMS sync is not Magento's mass consumer, which sets it: without it, the operations still
     * waiting in a bulk that runs longer than OPEN_TTL would be taken as lost and could be queued again.
     * A row deleted by Magento's retry is not added: its result is saved later.
     *
     * @param OperationInterface $operation
     * @return void
     */
    public function markStarted(OperationInterface $operation): void
    {
        $connection = $this->resourceConnection->getConnection();
        try {
            // NOW() of the database, as compared in getOpenRequests()
            $connection->update(
                $this->resourceConnection->getTableName(self::OPERATION_TABLE),
                ['started_at' => new Expression('NOW()')],
                [
                    'bulk_uuid = ?' => (string)$operation->getBulkUuid(),
                    'operation_key = ?' => (int)$operation->getId(),
                ]
            );
        } catch (\Exception $e) {
            // The sync still runs: only the protection against queueing it again after OPEN_TTL is weaker
            $this->logger->error('Cannot save the start of the CMS sync operation: ' . $e->getMessage(), [
                'bulk_uuid' => $operation->getBulkUuid(),
                'operation_key' => $operation->getId(),
            ]);
        }
    }

    /**
     * Save the result of an operation
     *
     * The data is saved too: a failed operation keeps only its failed items, so that a retry syncs only them.
     * The row is added again when Magento's retry deleted it.
     *
     * @param OperationInterface $operation
     * @param int $status
     * @param int|null $errorCode
     * @param string $message
     * @param string $serializedData
     * @return void
     */
    public function saveResult(
        OperationInterface $operation,
        int $status,
        ?int $errorCode,
        string $message,
        string $serializedData
    ): void {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::OPERATION_TABLE);
        $bind = [
            'status' => $status,
            'error_code' => $errorCode,
            'result_message' => mb_substr($message, 0, self::MAX_MESSAGE_LENGTH),
            'serialized_data' => $serializedData,
        ];
        $where = [
            'bulk_uuid = ?' => (string)$operation->getBulkUuid(),
            'operation_key = ?' => (int)$operation->getId(),
        ];

        try {
            if ($connection->update($table, $bind, $where) > 0) {
                return;
            }
            // Nothing changed is also 0 rows: only a missing row is added
            $select = $connection->select()->from($table, ['id']);
            foreach ($where as $condition => $value) {
                $select->where($condition, $value);
            }
            if ($connection->fetchOne($select)) {
                return;
            }
            $connection->insert($table, $bind + [
                'bulk_uuid' => (string)$operation->getBulkUuid(),
                'operation_key' => (int)$operation->getId(),
                'topic_name' => (string)$operation->getTopicName(),
            ]);
        } catch (\Exception $e) {
            // The sync is done: only its status in "Bulk Actions" is lost
            $this->logger->error('Cannot save the result of the CMS sync operation: ' . $e->getMessage(), [
                'bulk_uuid' => $operation->getBulkUuid(),
                'operation_key' => $operation->getId(),
                'status' => $status,
                'message' => $message,
            ]);
        }
    }
}
