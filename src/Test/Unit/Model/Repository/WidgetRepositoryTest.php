<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Repository;

use Magento\Framework\Api\DataObjectHelper;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Magento\Widget\Model\ResourceModel\Widget\Instance\Collection as InstanceCollection;
use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory as InstanceCollectionFactory;
use Magento\Widget\Model\Widget\Instance;
use Magento\Widget\Model\Widget\InstanceFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceInterfaceFactory;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceSearchResultsInterfaceFactory;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\Content\HashProvider;
use Sutunam\CmsDataSync\Model\WidgetInstance;
use Sutunam\CmsDataSync\Model\WidgetInstanceSearchResults;
use Sutunam\CmsDataSync\Model\WidgetRepository;
use Sutunam\CmsDataSync\Test\Unit\Model\History\DisabledHistoryTrait;
use Sutunam\CmsDataSync\Model\History\RequesterResolver;

/**
 * Widget repository behind /V1/sync/cmsWidget
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class WidgetRepositoryTest extends TestCase
{
    use DisabledHistoryTrait;

    private const PARAMETERS = '{"block_id":"<script>alert(1)</script>"}';

    /**
     * @var array<int, array> instance id => data of the saved widget instances
     */
    private $instances = [];

    /**
     * @var Instance[] instances created by the instance factory
     */
    private $created = [];

    /**
     * @var InstanceCollectionFactory|MockObject
     */
    private $collectionFactory;

    /**
     * @var DataHelper|MockObject
     */
    private $dataHelper;

    /**
     * @var ConfigHelper|MockObject
     */
    private $configHelper;

    /**
     * @var HashProvider|MockObject
     */
    private $hashProvider;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var array<int, string> calls of the data helper, in order
     */
    private $calls = [];

    /**
     * @var \Exception|null exception thrown by an instance save
     */
    private $saveFailure;

    /**
     * Create the dependencies; store ids are converted to codes "s<id>", theme "Hyva/default" has id 4
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->collectionFactory = $this->createStub(InstanceCollectionFactory::class);
        $this->configHelper = $this->createStub(ConfigHelper::class);
        $this->hashProvider = $this->createStub(HashProvider::class);
        $this->logger = $this->createStub(LoggerInterface::class);

        $this->dataHelper = $this->createStub(DataHelper::class);
        $this->dataHelper->method('getStoreCodesByIds')->willReturnCallback(static function ($storeIds): array {
            $codes = [];
            foreach ((array)$storeIds as $storeId) {
                $codes[$storeId] = 's' . $storeId;
            }
            return $codes;
        });
        $this->dataHelper->method('getThemeIdByCode')->willReturnCallback(static function ($code) {
            return $code === 'Hyva/default' ? '4' : false;
        });
        $this->dataHelper->method('getThemeCodeById')->willReturnCallback(static function ($themeId) {
            return (string)$themeId === '4' ? 'Hyva/default' : '';
        });
        $this->dataHelper->method('formatPageGroupsToSave')->willReturnCallback(static function ($groups): array {
            return ['formatted' => $groups];
        });
        $this->dataHelper->method('saveMediaFromRemoteHost')->willReturnCallback(function ($media) {
            $this->calls[] = 'media ' . $media;
            return true;
        });
    }

    /**
     * Every widget instance is returned with its store codes, theme code and page groups
     *
     * @return void
     */
    public function testGetAll(): void
    {
        $this->instances = [
            3 => ['instance_id' => 3, 'title' => 'A', 'theme_id' => 4, 'store_ids' => '0,1', 'page_groups' => ['g']],
            5 => ['instance_id' => 5, 'title' => 'B', 'theme_id' => 9, 'store_ids' => '2'],
        ];
        $collection = $this->createStub(InstanceCollection::class);
        $collection->method('getAllIds')->willReturn([3, 5]);
        $collection->method('getSize')->willReturn(2);
        $this->collectionFactory->method('create')->willReturn($collection);

        $results = $this->createRepository()->getAll();

        $this->assertInstanceOf(WidgetInstanceSearchResults::class, $results);
        $this->assertSame(2, $results->getTotalCount());
        [$first, $second] = $results->getItems();
        $this->assertSame(3, $first->getId());
        $this->assertSame('A', $first->getTitle());
        $this->assertSame(['0' => 's0', '1' => 's1'], $first->getStoreCodes());
        $this->assertSame('Hyva/default', $first->getThemeCode());
        $this->assertSame(['g'], $first->getPageGroups());
        $this->assertSame(5, $second->getId());
        $this->assertSame(['2' => 's2'], $second->getStoreCodes());
        $this->assertSame('', $second->getThemeCode());
    }

    /**
     * The list asks the hashes of all its instances at once and sets each one; null when it cannot be computed
     *
     * @return void
     */
    public function testGetAllSetsSyncHash(): void
    {
        $this->instances = [
            3 => ['instance_id' => 3, 'title' => 'A', 'theme_id' => 4, 'store_ids' => '0'],
            5 => ['instance_id' => 5, 'title' => 'B', 'theme_id' => 4, 'store_ids' => '1'],
        ];
        $collection = $this->createStub(InstanceCollection::class);
        $collection->method('getAllIds')->willReturn([3, 5]);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createMock(HashProvider::class);
        $this->hashProvider->expects($this->once())->method('getHashes')
            ->with(ApiHelper::CMS_TYPE_WIDGET, [3, 5])
            ->willReturn([3 => 'h3', 5 => null]);

        $items = $this->createRepository()->getAll()->getItems();

        $this->assertSame('h3', $items[0]->getSyncHash());
        $this->assertNull($items[1]->getSyncHash());
    }

    /**
     * The list answers without hashes when the hashes cannot be read
     *
     * @return void
     */
    public function testGetAllLeavesSyncHashNullWhenHashesFail(): void
    {
        $this->instances = [
            3 => ['instance_id' => 3, 'title' => 'A', 'theme_id' => 4, 'store_ids' => '0'],
            5 => ['instance_id' => 5, 'title' => 'B', 'theme_id' => 4, 'store_ids' => '1'],
        ];
        $collection = $this->createStub(InstanceCollection::class);
        $collection->method('getAllIds')->willReturn([3, 5]);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createStub(HashProvider::class);
        $this->hashProvider->method('getHashes')->willThrowException(new \RuntimeException('Connection lost'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === ApiHelper::CMS_TYPE_WIDGET && $context['exception'] === 'Connection lost';
            })
        );

        $items = $this->createRepository()->getAll()->getItems();

        $this->assertCount(2, $items);
        $this->assertNull($items[0]->getSyncHash());
        $this->assertNull($items[1]->getSyncHash());
    }

    /**
     * A widget found by identifier carries no hash: only the list answers do
     *
     * @return void
     */
    public function testGetByIdentifierDoesNotComputeHash(): void
    {
        $this->instances = [3 => ['instance_id' => 3, 'title' => 'A', 'theme_id' => 4, 'store_ids' => '0']];
        $collection = $this->createStub(InstanceCollection::class);
        $collection->method('getAllIds')->willReturn([3]);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createMock(HashProvider::class);
        $this->hashProvider->expects($this->never())->method('getHashes');

        $items = $this->createRepository()->getByIdentifier('banner', null)->getItems();

        $this->assertNull($items[0]->getSyncHash());
    }

    /**
     * Widget instances are searched by identifier; the store filter matches the given store ids only
     *
     * @return void
     */
    public function testGetByIdentifierStoreFilter(): void
    {
        $this->instances = [3 => ['instance_id' => 3, 'identifier' => 'banner', 'store_ids' => '0']];
        $cases = [
            'all store views' => ['0', [['0'], false]],
            'store views' => ['1,2', [['1', '2'], false]],
            'null' => [null, null],
            'empty' => ['', null],
        ];
        foreach ($cases as $name => [$storeIds, $storeFilter]) {
            $calls = ['filter' => [], 'store' => null];
            $collection = $this->createStub(InstanceCollection::class);
            $collection->method('addFieldToFilter')->willReturnCallback(
                function ($field, $condition) use (&$calls, $collection) {
                    $calls['filter'][$field] = $condition;
                    return $collection;
                }
            );
            $collection->method('addStoreFilter')->willReturnCallback(
                function ($store, $withDefault) use (&$calls, $collection) {
                    $calls['store'] = [$store, $withDefault];
                    return $collection;
                }
            );
            $collection->method('getAllIds')->willReturn([3]);
            $this->collectionFactory = $this->createStub(InstanceCollectionFactory::class);
            $this->collectionFactory->method('create')->willReturn($collection);

            $results = $this->createRepository()->getByIdentifier('banner', $storeIds);

            $this->assertSame(['identifier' => ['eq' => 'banner']], $calls['filter'], $name);
            $this->assertSame($storeFilter, $calls['store'], $name);
            $this->assertSame(1, $results->getTotalCount(), $name);
            $this->assertSame('banner', $results->getItems()[0]->getIdentifier(), $name);
            $this->assertSame(['0' => 's0'], $results->getItems()[0]->getStoreCodes(), $name);
        }
    }

    /**
     * An existing widget is not saved when overwrite is disabled
     *
     * @return void
     */
    public function testSaveRefusesOverwriteWhenDisabled(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(false);

        try {
            $this->createRepository()->save($this->createWidget(
                ['instance_id' => 3, 'instance_code' => 'cms_static_block', 'theme_code' => 'Hyva/default']
            ));
            $this->fail('An exception is expected');
        } catch (CouldNotSaveException $e) {
            $this->assertSame([], $this->created, 'Nothing is loaded or saved');
        }
    }

    /**
     * A widget of a theme unknown locally is refused
     *
     * @return void
     */
    public function testSaveRefusesUnknownTheme(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);

        try {
            $this->createRepository()->save(
                $this->createWidget(['instance_code' => 'cms_static_block', 'theme_code' => 'Unknown/theme'])
            );
            $this->fail('An exception is expected');
        } catch (CouldNotSaveException $e) {
            $this->assertSame([], $this->instances, 'Nothing is saved');
        }
    }

    /**
     * A new widget is saved with its decoded parameters, local theme id, current store, page groups and media
     *
     * @return void
     */
    public function testSaveNewWidget(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->configHelper->method('isSyncMedia')->willReturn(true);
        $widget = $this->createWidget([
            'instance_code' => 'cms_static_block',
            'title' => 'Banner',
            'theme_code' => 'Hyva/default',
            'widget_parameters' => ContentCodec::MARKER . base64_encode(self::PARAMETERS),
            'page_groups' => [['page_group' => 'all_pages']],
            'media' => ['wysiwyg/a.jpg'],
        ]);

        $instance = $this->createRepository(2)->save($widget);

        $this->assertSame($this->created[0], $instance);
        $saved = $this->instances['new'];
        $this->assertSame('Banner', $saved['title']);
        $this->assertSame('4', $saved['theme_id']);
        $this->assertSame(self::PARAMETERS, $saved['widget_parameters']);
        $this->assertSame([2], $saved['store_ids']);
        $this->assertSame(['formatted' => [['page_group' => 'all_pages']]], $saved['page_groups']);
        $this->assertSame(['save', 'media wysiwyg/a.jpg'], $this->calls, 'Media are saved after the widget');
    }

    /**
     * An existing widget is loaded and updated, keeping its store views; media need Sync Media
     *
     * @return void
     */
    public function testSaveExistingWidget(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->configHelper->method('isSyncMedia')->willReturn(false);
        $this->instances[3] = ['instance_id' => 3, 'title' => 'Old'];
        $widget = $this->createWidget([
            'instance_id' => 3,
            'instance_code' => 'cms_static_block',
            'title' => 'New',
            'theme_code' => 'Hyva/default',
            'store_ids' => [1],
            'media' => ['wysiwyg/a.jpg'],
        ]);

        $this->createRepository()->save($widget);

        $this->assertSame('New', $this->instances[3]['title']);
        $this->assertSame([1], $this->instances[3]['store_ids']);
        $this->assertArrayNotHasKey('page_groups', $this->instances[3]);
        $this->assertSame(['load 3', 'save'], $this->calls);
    }

    /**
     * A save failure is thrown as "could not save" with its message
     *
     * @return void
     */
    public function testSaveFailure(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->saveFailure = new \RuntimeException('Invalid layout handle');

        $this->expectException(CouldNotSaveException::class);
        $this->expectExceptionMessage('Invalid layout handle');
        $this->createRepository()->save($this->createWidget(
            ['instance_code' => 'cms_static_block', 'theme_code' => 'Hyva/default', 'store_ids' => [1]]
        ));
    }

    /**
     * Create the repository; the instance factory creates instances that load from and save to $this->instances
     *
     * @param int $currentStoreId
     * @return WidgetRepository
     */
    private function createRepository(int $currentStoreId = 1): WidgetRepository
    {
        $instanceFactory = $this->createStub(InstanceFactory::class);
        $instanceFactory->method('create')->willReturnCallback(function () {
            $instance = $this->createInstance();
            $instance->setIdFieldName('instance_id');
            $instance->onLoad = function (Instance $instance, $instanceId): Instance {
                $this->calls[] = 'load ' . $instanceId;
                $instance->setData($this->instances[$instanceId] ?? []);
                return $instance;
            };
            $instance->onSave = function (Instance $instance): Instance {
                $this->calls[] = 'save';
                if ($this->saveFailure !== null) {
                    throw $this->saveFailure;
                }
                $this->instances[$instance->getId() ?: 'new'] = $instance->getData();
                return $instance;
            };
            $this->created[] = $instance;
            return $instance;
        });
        // The load calls of the DTO conversion are not part of the save scenarios
        $this->calls = [];

        $searchResultsFactory = $this->createStub(WidgetInstanceSearchResultsInterfaceFactory::class);
        $searchResultsFactory->method('create')->willReturnCallback(static function () {
            return new WidgetInstanceSearchResults();
        });
        $widgetFactory = $this->createStub(WidgetInstanceInterfaceFactory::class);
        $widgetFactory->method('create')->willReturnCallback(function () {
            return $this->createWidget([]);
        });
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($currentStoreId);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new WidgetRepository(
            $instanceFactory,
            $this->collectionFactory,
            $this->dataHelper,
            $this->configHelper,
            $searchResultsFactory,
            $widgetFactory,
            $this->createStub(DataObjectHelper::class),
            $storeManager,
            new ContentCodec(
                $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
                new NullLogger()
            ),
            $this->createDisabledHistoryRecorder(),
            $this->createStub(RequesterResolver::class),
            $this->hashProvider,
            $this->logger
        );
    }

    /**
     * Create a widget instance whose load and save call the closures of the test
     *
     * @return Instance
     */
    private function createInstance(): Instance
    {
        return new class extends Instance {
            /**
             * @var callable
             */
            public $onLoad;

            /**
             * @var callable
             */
            public $onSave;

            /**
             * Create the instance without its dependencies
             */
            public function __construct()
            {
                // No dependency: load and save are replaced
            }

            /**
             * Load the instance from the test
             *
             * @param int $modelId
             * @param string|null $field
             * @return Instance
             */
            public function load($modelId, $field = null)
            {
                return ($this->onLoad)($this, $modelId);
            }

            /**
             * Save the instance in the test
             *
             * @return Instance
             */
            public function save()
            {
                return ($this->onSave)($this);
            }
        };
    }

    /**
     * Create a widget instance DTO with data
     *
     * @param array $data
     * @return WidgetInstance
     */
    private function createWidget(array $data): WidgetInstance
    {
        /** @var WidgetInstance $widget */
        $widget = (new \ReflectionClass(WidgetInstance::class))->newInstanceWithoutConstructor();
        $widget->setIdFieldName('instance_id');
        $widget->setData($data);

        return $widget;
    }
}
