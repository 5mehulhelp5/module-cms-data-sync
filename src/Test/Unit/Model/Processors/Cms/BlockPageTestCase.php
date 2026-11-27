<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Processors\Cms;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\AbstractModel;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Sutunam\CmsDataSync\Test\Unit\Model\History\DisabledHistoryTrait;

/**
 * Shared tests of the Block and Page processors, run against an in-memory local host and a fake remote host
 *
 * Local store views: admin (0), default (1), fr (2), de (3, not on the remote host).
 * Remote store views: admin (0), default (11), fr (12), en (13, not on the local host).
 */
abstract class BlockPageTestCase extends TestCase
{
    use DisabledHistoryTrait;

    /**
     * Local store view codes by ID
     */
    protected const LOCAL_STORES = [0 => 'admin', 1 => 'default', 2 => 'fr', 3 => 'de'];

    /**
     * Remote store view IDs by code
     */
    protected const REMOTE_STORES = ['admin' => 0, 'default' => 11, 'fr' => 12, 'en' => 13];

    /**
     * Base URL of the remote host, replaced in the content of a pull
     */
    protected const REMOTE_URL = 'https://remote.test/';

    /**
     * Base URL of the local host, replaced in the content of a push
     */
    protected const LOCAL_URL = 'https://local.test/';

    /**
     * Name of the remote host
     */
    protected const SITE_NAME = 'REMOTE';

    /**
     * True when the request of the remote store views fails (no answer or an error)
     *
     * @var bool
     */
    protected $remoteStoreViewsFailed = false;

    /**
     * First ID of the local items created by a test
     */
    protected const FIRST_NEW_ID = 100;

    /**
     * @var ProcessorInterface
     */
    protected $processor;

    /**
     * Saved local items by ID: the "database" of the local host
     *
     * @var array<int, AbstractModel>
     */
    protected $localItems = [];

    /**
     * @var int
     */
    protected $nextId = self::FIRST_NEW_ID;

    /**
     * Item IDs whose save fails, 'new' for a new item
     *
     * @var array<int|string>
     */
    protected $saveFailures = [];

    /**
     * @var bool
     */
    protected $overwrite = true;

    /**
     * @var bool
     */
    protected $syncMedia = false;

    /**
     * @var bool
     */
    protected $mediaFailure = false;

    /**
     * Sync configs of the remote host
     *
     * @var array<string, mixed>
     */
    protected $remoteConfigs = [];

    /**
     * Reason returned by ApiHelper::getCmsSyncConfigsError()
     *
     * @var string
     */
    protected $remoteConfigsError = '';

    /**
     * Every remote item, as returned by ApiHelper::getAllCms()
     *
     * @var array[]
     */
    protected $remoteAll = [];

    /**
     * Result of ApiHelper::isAllCmsFailed(): the remote list could not be fetched
     *
     * @var bool
     */
    protected $remoteAllFailed = false;

    /**
     * Result of ApiHelper::getDataByIdentifierForStores() by identifier (merged into the default result)
     *
     * @var array<string, array<string, mixed>>
     */
    protected $remoteLookup = [];

    /**
     * Calls of ApiHelper::getDataByIdentifierForStores(): identifier and remote store IDs
     *
     * @var array[]
     */
    protected $lookupCalls = [];

    /**
     * Requests sent to the remote host: method, endpoint, data
     *
     * @var array[]
     */
    protected $requests = [];

    /**
     * Answer of the remote host to a request, given the method and the endpoint (null: success)
     *
     * @var callable|null
     */
    protected $apiResponder;

    /**
     * Calls of the media sync: content and overwrite flag
     *
     * @var array[]
     */
    protected $mediaCalls = [];

    /**
     * Results given to the result logger, in its "records" list
     *
     * @var \stdClass
     */
    protected $recorded;

    /**
     * True when the unchanged items are skipped (ChangeDetector::isEnabled())
     *
     * @var bool
     */
    protected $skipUnchanged = false;

    /**
     * Local hashes by local item ID, given by ChangeDetector::getLocalHashes()
     *
     * @var array<int, string|null>
     */
    protected $localHashes = [];

    /**
     * Exception thrown by ChangeDetector::getLocalHashes(), if any
     *
     * @var \Throwable|null
     */
    protected $hashFailure;

    /**
     * Context of the errors given to the logger
     *
     * @var array[]
     */
    protected $loggedErrors = [];

    /**
     * Sizes of the "in" lists of the collection filters
     *
     * @var int[]
     */
    protected $inFilterSizes = [];

    /**
     * Calls of ChangeDetector::getLocalHashes(): the type and the local IDs
     *
     * @var array[]
     */
    protected $hashCalls = [];

    /**
     * Calls of ChangeDetector::isUnchanged(): the local hash and the remote items
     *
     * @var array[]
     */
    protected $unchangedCalls = [];

    /**
     * Get the tested processor class
     *
     * @return string
     */
    abstract protected function getProcessorClass(): string;

    /**
     * Get the CMS model class
     *
     * @return string
     */
    abstract protected function getModelClass(): string;

    /**
     * Get the CMS resource model class
     *
     * @return string
     */
    abstract protected function getResourceClass(): string;

    /**
     * Get the CMS repository class
     *
     * @return string
     */
    abstract protected function getRepositoryClass(): string;

    /**
     * Get the CMS model factory class
     *
     * @return string
     */
    abstract protected function getFactoryClass(): string;

    /**
     * Get the CMS collection class
     *
     * @return string
     */
    abstract protected function getCollectionClass(): string;

    /**
     * Get the CMS collection factory class
     *
     * @return string
     */
    abstract protected function getCollectionFactoryClass(): string;

    /**
     * Get the ID field of the CMS model
     *
     * @return string
     */
    abstract protected function getIdField(): string;

    /**
     * Get the CMS type of the processor (ApiHelper::CMS_TYPE_*)
     *
     * @return string
     */
    abstract protected function getCmsType(): string;

    /**
     * Get the key of the item in the data of a push request
     *
     * @return string
     */
    abstract protected function getDataKey(): string;

    /**
     * Get the REST endpoint of the remote host for this CMS type
     *
     * @return string
     */
    abstract protected function getEndpoint(): string;

    /**
     * Get the messages of the processor by key, with %1, %2 placeholders
     *
     * @return array<string, string>
     */
    abstract protected function getMessages(): array;

    /**
     * Reset the fake hosts and build the processor
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->resetWorld();
        $this->buildProcessor();
    }

    /**
     * Reset the local items, the remote host and the recorded calls
     *
     * @return void
     */
    protected function resetWorld(): void
    {
        $this->localItems = [];
        $this->nextId = self::FIRST_NEW_ID;
        $this->saveFailures = [];
        $this->overwrite = true;
        $this->syncMedia = false;
        $this->mediaFailure = false;
        $this->remoteConfigs = [
            ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE => 1,
            ContentCodec::CONFIG_KEY => ContentCodec::ENCODING,
        ];
        $this->remoteConfigsError = '';
        $this->remoteAll = [];
        $this->remoteAllFailed = false;
        $this->remoteLookup = [];
        $this->lookupCalls = [];
        $this->requests = [];
        $this->apiResponder = null;
        $this->mediaCalls = [];
        $this->skipUnchanged = false;
        $this->localHashes = [];
        $this->hashCalls = [];
        $this->hashFailure = null;
        $this->loggedErrors = [];
        $this->inFilterSizes = [];
        $this->unchangedCalls = [];
        $this->recorded = new \stdClass();
        $this->recorded->records = [];
    }

    /**
     * Build the processor with fakes of its dependencies
     *
     * @return void
     */
    protected function buildProcessor(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function ($message, array $context = []) {
            $this->loggedErrors[] = $context;
        });
        $apiHelper = $this->createApiHelper();
        $resultLogger = $this->createResultLogger();
        $class = $this->getProcessorClass();

        $this->processor = new $class(
            $this->createRepository(),
            $this->createFactory(),
            $apiHelper,
            $this->createApiConnection(),
            $this->createDataHelper($apiHelper, $logger),
            $this->createConfigHelper(),
            $this->createCollectionFactory(),
            $logger,
            $resultLogger,
            new ItemSyncer(
                $resultLogger,
                $logger,
                $this->createDisabledHistoryRecorder(),
                $this->createStub(ConfigHelper::class)
            ),
            new ContentCodec(
                $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
                new NullLogger()
            ),
            $this->createChangeDetector()
        );
    }

    /**
     * Create the fake change detector, driven by the skipUnchanged and localHashes properties
     *
     * @return ChangeDetector
     */
    private function createChangeDetector(): ChangeDetector
    {
        $detector = $this->createStub(ChangeDetector::class);
        $detector->method('isEnabled')->willReturnCallback(function (): bool {
            return $this->skipUnchanged;
        });
        $detector->method('getLocalHashes')->willReturnCallback(function (string $type, array $ids): array {
            if ($this->hashFailure !== null) {
                throw $this->hashFailure;
            }
            $this->hashCalls[] = [$type, $ids];
            $hashes = [];
            foreach ($ids as $id) {
                $hashes[$id] = $this->localHashes[$id] ?? null;
            }

            return $hashes;
        });
        $detector->method('isUnchanged')->willReturnCallback(function (?string $localHash, array $remote): bool {
            $this->unchangedCalls[] = [$localHash, $remote];

            return $localHash !== null && $localHash === ($remote[0]['sync_hash'] ?? null);
        });

        return $detector;
    }

    /**
     * Get a message of the processor
     *
     * @param string $key
     * @param mixed ...$args
     * @return string
     */
    protected function msg(string $key, ...$args): string
    {
        $replacements = [];
        foreach (array_values($args) as $index => $arg) {
            $replacements['%' . ($index + 1)] = (string)$arg;
        }

        return strtr($this->getMessages()[$key], $replacements);
    }

    /**
     * Get a message of a result as text
     *
     * @param array $result
     * @param string $key
     * @return string
     */
    protected function text(array $result, string $key): string
    {
        return (string)($result[$key] ?? '');
    }

    /**
     * Add a local item
     *
     * @param int $id
     * @param int[] $storeIds
     * @param array<string, mixed> $data
     * @return void
     */
    protected function addLocalItem(int $id, array $storeIds, array $data = []): void
    {
        $item = $this->newModel();
        $item->setData(array_merge([
            'identifier' => 'footer',
            'title' => 'Local title',
            'content' => 'Local content',
            'is_active' => 1,
        ], $data));
        $item->setData('store_id', $storeIds);
        $item->setId($id);
        $this->localItems[$id] = $item;
    }

    /**
     * Build a remote item
     *
     * @param int $id
     * @param string[] $storeCodes
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function remoteItem(int $id, array $storeCodes, array $data = []): array
    {
        $storeIds = [];
        foreach ($storeCodes as $code) {
            $storeIds[] = self::REMOTE_STORES[$code];
        }

        return array_merge([
            'id' => $id,
            'identifier' => 'footer',
            'title' => 'Remote title ' . $id,
            'content' => 'Remote content ' . $id . ' ' . self::REMOTE_URL . 'img.png',
            'active' => 1,
            'store_id' => $storeIds,
            'store_code' => $storeCodes,
        ], $data);
    }

    /**
     * Get the saved local item
     *
     * @param int $id
     * @return AbstractModel
     */
    protected function local(int $id): AbstractModel
    {
        $this->assertArrayHasKey($id, $this->localItems, sprintf('Local item %d exists', $id));

        return $this->localItems[$id];
    }

    /**
     * Get the sorted store view IDs of a saved local item
     *
     * @param int $id
     * @return int[]
     */
    protected function storesOf(int $id): array
    {
        return $this->sorted((array)$this->local($id)->getStores());
    }

    /**
     * Get the local items created by the test, by ID
     *
     * @return array<int, AbstractModel>
     */
    protected function createdItems(): array
    {
        return array_filter($this->localItems, function ($id): bool {
            return $id >= self::FIRST_NEW_ID;
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Sort integer values
     *
     * @param array $values
     * @return int[]
     */
    protected function sorted(array $values): array
    {
        $values = array_map('intval', array_values($values));
        sort($values);

        return $values;
    }

    /**
     * Get the results given to the result logger for a kind of record
     *
     * @param string $kind result or notCreated
     * @return array[]
     */
    protected function recordedOf(string $kind): array
    {
        return array_values(array_filter($this->recorded->records, function (array $record) use ($kind) {
            return $record['kind'] === $kind;
        }));
    }

    /**
     * Get the item IDs of the results given to the result logger for a kind of record
     *
     * @param string $kind
     * @return int[]
     */
    protected function recordedIds(string $kind): array
    {
        return $this->sorted(array_column($this->recordedOf($kind), 'id'));
    }

    /**
     * Get the requests sent to the remote host with a method
     *
     * @param string $method
     * @return array[]
     */
    protected function requestsOf(string $method): array
    {
        return array_values(array_filter($this->requests, function (array $request) use ($method) {
            return $request['method'] === $method;
        }));
    }

    /**
     * Get the store IDs of the item in a request
     *
     * @param array $request
     * @return int[]
     */
    protected function requestStores(array $request): array
    {
        return $this->sorted(array_unique((array)$request['data'][$this->getDataKey()]['store_id']));
    }

    /**
     * Assert the counters of a "Pull All" or "Push All" result
     *
     * @param array $result
     * @param int $updated
     * @param int $created
     * @param int $failed
     * @param int $skipped
     * @param string $message
     * @return void
     */
    protected function assertCounters(
        array $result,
        int $updated,
        int $created,
        int $failed,
        int $skipped,
        string $message = ''
    ): void {
        $this->assertSame(
            [
                'total_update_success' => $updated,
                'total_create_success' => $created,
                'total_failed' => $failed,
                'total_skipped' => $skipped,
            ],
            array_intersect_key($result, array_flip([
                'total_update_success',
                'total_create_success',
                'total_failed',
                'total_skipped',
            ])),
            $message
        );
    }

    /**
     * Create a CMS model without database: its saves go to the fake resource model
     *
     * @return AbstractModel
     */
    protected function newModel(): AbstractModel
    {
        $model = (new \ReflectionClass($this->getModelClass()))->newInstanceWithoutConstructor();
        $resource = $this->createStub($this->getResourceClass());
        $resource->method('save')->willReturnCallback(function (AbstractModel $object) use ($resource) {
            $this->saveModel($object);

            return $resource;
        });
        (new \ReflectionProperty(AbstractModel::class, '_resource'))->setValue($model, $resource);

        return $model;
    }

    /**
     * Save a model in the local items, or fail as configured
     *
     * @param AbstractModel $object
     * @return void
     * @throws \RuntimeException
     */
    private function saveModel(AbstractModel $object): void
    {
        $key = $object->getId() === null ? 'new' : (int)$object->getId();
        if (in_array($key, $this->saveFailures, true)) {
            throw new \RuntimeException('Save failed for ' . $key);
        }
        if ($key === 'new') {
            $object->setId($this->nextId++);
        }
        $this->localItems[(int)$object->getId()] = clone $object;
    }

    /**
     * Create the repository: a loaded item is a copy of the saved one
     *
     * @return object
     */
    private function createRepository()
    {
        $repository = $this->createStub($this->getRepositoryClass());
        $repository->method('getById')->willReturnCallback(function ($id) {
            if (!isset($this->localItems[(int)$id])) {
                throw new NoSuchEntityException(__('No item with ID "%1"', $id));
            }

            return clone $this->localItems[(int)$id];
        });

        return $repository;
    }

    /**
     * Create the model factory
     *
     * @return object
     */
    private function createFactory()
    {
        $factory = $this->createStub($this->getFactoryClass());
        $factory->method('create')->willReturnCallback(function () {
            return $this->newModel();
        });

        return $factory;
    }

    /**
     * Create the collection factory: each collection reads the local items once, when first used
     *
     * @return object
     */
    private function createCollectionFactory()
    {
        $factory = $this->createStub($this->getCollectionFactoryClass());
        $factory->method('create')->willReturnCallback(function () {
            return $this->createCollection();
        });

        return $factory;
    }

    /**
     * Create a collection of local items, filtered as the CMS collections do
     *
     * @return object
     */
    private function createCollection()
    {
        $filters = [];
        $loaded = null;
        $collection = $this->createStub($this->getCollectionClass());
        $collection->method('addFieldToFilter')->willReturnCallback(
            function ($field, $condition = null) use (&$filters, &$collection) {
                if (is_array($condition) && array_key_exists('in', $condition) && !$condition['in']) {
                    // MySQL rejects the "IN ()" that an empty list renders
                    throw new \LogicException('Empty IN () filter on ' . $field);
                }
                if (is_array($condition) && isset($condition['in'])) {
                    $this->inFilterSizes[] = count($condition['in']);
                }
                $filters[] = [$field, $condition];

                return $collection;
            }
        );
        $collection->method('addStoreFilter')->willReturnCallback(
            function ($store, $withAdmin = true) use (&$filters, &$collection) {
                $storeIds = array_map('intval', (array)$store);
                if ($withAdmin) {
                    $storeIds[] = 0;
                }
                $filters[] = ['store_id', ['in' => $storeIds]];

                return $collection;
            }
        );
        $load = function () use (&$filters, &$loaded): array {
            if ($loaded === null) {
                $loaded = $this->filterLocalItems($filters);
            }

            return $loaded;
        };
        $collection->method('getSize')->willReturnCallback(function () use ($load) {
            return count($load());
        });
        $collection->method('getIterator')->willReturnCallback(function () use ($load) {
            return new \ArrayIterator(array_values($load()));
        });
        $collection->method('getAllIds')->willReturnCallback(function () use ($load) {
            return array_keys($load());
        });

        return $collection;
    }

    /**
     * Get copies of the local items matching collection filters
     *
     * @param array[] $filters
     * @return array<int, AbstractModel>
     * @throws \LogicException
     */
    private function filterLocalItems(array $filters): array
    {
        $items = [];
        foreach ($this->localItems as $id => $item) {
            foreach ($filters as [$field, $condition]) {
                if ($field === 'identifier' && isset($condition['in'])) {
                    $matches = in_array(
                        (string)$item->getData('identifier'),
                        array_map('strval', $condition['in']),
                        true
                    );
                } elseif ($field === 'identifier') {
                    $matches = (string)$item->getData('identifier') === (string)$condition['eq'];
                } elseif ($field === 'store_id') {
                    $matches = (bool)array_intersect(
                        array_map('intval', (array)$item->getStores()),
                        array_map('intval', (array)$condition['in'])
                    );
                } elseif ($field === $this->getIdField()) {
                    $matches = $id !== (int)$condition['neq'];
                } else {
                    throw new \LogicException('Unexpected collection filter ' . $field);
                }
                if (!$matches) {
                    continue 2;
                }
            }
            $items[$id] = clone $item;
        }

        return $items;
    }

    /**
     * Create the API helper of the fake remote host
     *
     * @return ApiHelper
     */
    private function createApiHelper(): ApiHelper
    {
        $apiHelper = $this->createStub(ApiHelper::class);
        $apiHelper->method('getAllCms')->willReturnCallback(function () {
            return $this->remoteAll;
        });
        $apiHelper->method('isAllCmsFailed')->willReturnCallback(function () {
            return $this->remoteAllFailed;
        });
        $apiHelper->method('getCmsSyncConfigs')->willReturnCallback(function () {
            return $this->remoteConfigs;
        });
        $apiHelper->method('getCmsSyncConfigsError')->willReturnCallback(function () {
            return $this->remoteConfigsError;
        });
        $apiHelper->method('getDataByIdentifierForStores')->willReturnCallback(
            function ($identifier, $cmsType, array $remoteStoreIds) {
                $this->lookupCalls[] = ['identifier' => $identifier, 'store_ids' => $remoteStoreIds];

                return array_merge(
                    [
                        'items' => [],
                        'all_store_views' => false,
                        'store_ids' => array_map('intval', $remoteStoreIds),
                        'failed' => false,
                    ],
                    $this->remoteLookup[(string)$identifier] ?? []
                );
            }
        );

        return $apiHelper;
    }

    /**
     * Create the connection to the fake remote host
     *
     * @return ApiConnection
     */
    private function createApiConnection(): ApiConnection
    {
        $connection = $this->createStub(ApiConnection::class);
        $connection->method('request')->willReturnCallback(
            function ($method, $endpoint, $params = [], $data = []) {
                $this->requests[] = ['method' => $method, 'endpoint' => $endpoint, 'data' => $data];
                $response = $this->apiResponder ? ($this->apiResponder)($method, $endpoint) : null;

                return $response ?? ['success' => true, 'data' => ['id' => 900 + count($this->requests)]];
            }
        );

        return $connection;
    }

    /**
     * Create the config helper
     *
     * @return ConfigHelper
     */
    private function createConfigHelper(): ConfigHelper
    {
        $config = $this->createStub(ConfigHelper::class);
        $config->method('isOverwrite')->willReturnCallback(function () {
            return $this->overwrite;
        });
        $config->method('isSyncMedia')->willReturnCallback(function () {
            return $this->syncMedia;
        });
        $config->method('getSiteName')->willReturn(self::SITE_NAME);

        return $config;
    }

    /**
     * Create the result logger: the results are kept in memory, the status of a result is computed as is
     *
     * @return SyncResultLogger
     */
    private function createResultLogger(): SyncResultLogger
    {
        return new class ($this->recorded) extends SyncResultLogger {
            /**
             * @var \stdClass
             */
            private $log;

            /**
             * Keep the records in the given list
             *
             * @param \stdClass $log
             */
            public function __construct(\stdClass $log)
            {
                $this->log = $log;
            }

            /**
             * Keep the result of an item
             *
             * @param string $type
             * @param string $action
             * @param int $cmsId
             * @param array $response
             * @return void
             */
            public function logResult(string $type, string $action, int $cmsId, array $response): void
            {
                $this->log->records[] = [
                    'kind' => 'result',
                    'type' => $type,
                    'action' => $action,
                    'id' => $cmsId,
                    'status' => $this->getStatus($response),
                    'response' => $response,
                ];
            }

            /**
             * Keep a remote item that could not be created
             *
             * @param string $type
             * @param string $identifier
             * @param mixed $storeCodes
             * @param string $message
             * @return void
             */
            public function logNotCreated(string $type, string $identifier, $storeCodes, string $message): void
            {
                $this->log->records[] = [
                    'kind' => 'notCreated',
                    'type' => $type,
                    'id' => 0,
                    'identifier' => $identifier,
                    'store_codes' => $storeCodes,
                    'message' => $message,
                ];
            }
        };
    }

    /**
     * Create the data helper: real store views mapping, fake content and media handling
     *
     * @param ApiHelper $apiHelper
     * @param LoggerInterface $logger
     * @return DataHelper
     */
    private function createDataHelper(ApiHelper $apiHelper, LoggerInterface $logger): DataHelper
    {
        $stores = [];
        foreach (self::LOCAL_STORES as $storeId => $code) {
            $store = $this->createStub(Store::class);
            // Store IDs are read from the database as strings
            $store->method('getId')->willReturn((string)$storeId);
            $store->method('getCode')->willReturn($code);
            $stores[$storeId] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($storeId = null) use ($stores) {
            if (!isset($stores[(int)$storeId])) {
                throw new NoSuchEntityException(__('No store view %1', $storeId));
            }

            return $stores[(int)$storeId];
        });
        $storeManager->method('getStores')->willReturn(array_diff_key($stores, [0 => true]));
        $storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $storeRepository->method('get')->willReturnCallback(function ($code) use ($stores) {
            $storeId = array_search($code, self::LOCAL_STORES, true);
            if ($storeId === false) {
                throw new NoSuchEntityException(__('No store view %1', $code));
            }

            return $stores[$storeId];
        });
        $remoteStoreViews = [];
        foreach (self::REMOTE_STORES as $code => $storeId) {
            $remoteStoreViews[$code] = [ApiHelper::TYPE_ID => $storeId, ApiHelper::TYPE_CODE => $code];
        }
        if ($this->remoteStoreViewsFailed) {
            $remoteStoreViews = [];
        }
        $fakes = [
            'replaceDomain' => function ($content, $action) {
                if ($content === null || $content === '') {
                    return null;
                }

                return $action === ApiHelper::REQUEST_SYNC_TYPE_PULL
                    ? str_replace(self::REMOTE_URL, self::LOCAL_URL, $content)
                    : str_replace(self::LOCAL_URL, self::REMOTE_URL, $content);
            },
            'getAllImages' => function ($content) {
                return strpos((string)$content, 'img.png') !== false ? ['wysiwyg/img.png'] : [];
            },
            'saveAllImages' => function ($content) {
                $this->mediaCalls[] = ['content' => $content];
                if ($this->mediaFailure) {
                    throw new \RuntimeException('Media failed');
                }
            },
        ];

        return new class (
            $storeManager,
            $storeRepository,
            $apiHelper,
            $logger,
            $remoteStoreViews,
            $fakes
        ) extends DataHelper {
            /**
             * @var callable[]
             */
            private $fakes;

            /**
             * Set the dependencies used by the store views mapping
             *
             * @param StoreManagerInterface $storeManager
             * @param StoreRepositoryInterface $storeRepository
             * @param ApiHelper $apiHelper
             * @param LoggerInterface $logger
             * @param array $remoteStoreViews
             * @param callable[] $fakes
             */
            public function __construct(
                StoreManagerInterface $storeManager,
                StoreRepositoryInterface $storeRepository,
                ApiHelper $apiHelper,
                LoggerInterface $logger,
                array $remoteStoreViews,
                array $fakes
            ) {
                $this->storeManager = $storeManager;
                $this->storeRepository = $storeRepository;
                $this->apiHelper = $apiHelper;
                $this->logger = $logger;
                $this->remoteStoreViews = $remoteStoreViews;
                $this->fakes = $fakes;
            }

            /**
             * Replace the host URL in the content
             *
             * @param string $cmsContent
             * @param string $action
             * @return string|null
             */
            public function replaceDomainInContentByAction($cmsContent, $action): ?string
            {
                return ($this->fakes['replaceDomain'])($cmsContent, $action);
            }

            /**
             * Get the media paths of the content
             *
             * @param string $cmsContent
             * @return array
             */
            public function getAllImageFromCmsContent($cmsContent)
            {
                return ($this->fakes['getAllImages'])($cmsContent);
            }

            /**
             * Keep the media sync call
             *
             * @param string $cmsContent
             * @param bool|int $isOverwrite
             * @return void
             */
            public function saveAllImageFromCmsContent($cmsContent)
            {
                ($this->fakes['saveAllImages'])($cmsContent);
            }
        };
    }
}
