<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Repository;

use Magento\Framework\AuthorizationInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Magento\Cms\Model\ResourceModel\Page as ResourcePage;
use Magento\Cms\Model\ResourceModel\Page\Collection as PageCollection;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\Api\DataObjectHelper;
use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResults;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Api\Data\PageInterface as SutunamPageInterface;
use Sutunam\CmsDataSync\Api\Data\PageInterfaceFactory;
use Sutunam\CmsDataSync\Api\Data\PageSearchResultsInterfaceFactory;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\Content\HashProvider;
use Sutunam\CmsDataSync\Model\Page;
use Sutunam\CmsDataSync\Model\PageFactory;
use Sutunam\CmsDataSync\Model\PageRepository;
use Sutunam\CmsDataSync\Test\Unit\Model\History\DisabledHistoryTrait;
use Sutunam\CmsDataSync\Model\History\RequesterResolver;

/**
 * Page repository behind /V1/sync/cmsPage
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class PageRepositoryTest extends TestCase
{
    use DisabledHistoryTrait;

    private const SCRIPT_CONTENT = '<script>window.a = 1;</script><p>Text</p>';

    /**
     * @var PageCollectionFactory|MockObject
     */
    private $collectionFactory;

    /**
     * @var CollectionProcessorInterface|MockObject
     */
    private $collectionProcessor;

    /**
     * @var ResourcePage|MockObject
     */
    private $resource;

    /**
     * @var PageFactory|MockObject
     */
    private $pageFactory;

    /**
     * @var DataObjectHelper|MockObject
     */
    private $dataObjectHelper;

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
     * @var array<int, array{media: mixed, overwrite: mixed}> saved media
     */
    private $savedMedia = [];

    /**
     * Create the dependencies; store ids are converted to codes "s<id>"
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->collectionFactory = $this->createStub(PageCollectionFactory::class);
        $this->collectionProcessor = $this->createStub(CollectionProcessorInterface::class);
        $this->resource = $this->createStub(ResourcePage::class);
        $this->pageFactory = $this->createStub(PageFactory::class);
        $this->dataObjectHelper = $this->createStub(DataObjectHelper::class);
        $this->configHelper = $this->createStub(ConfigHelper::class);
        $this->hashProvider = $this->createStub(HashProvider::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    /**
     * A page is loaded by id with its store codes
     *
     * @return void
     */
    public function testGetById(): void
    {
        $page = $this->getMockBuilder(Page::class)->disableOriginalConstructor()->onlyMethods(['load'])->getMock();
        $page->expects($this->once())->method('load')->with(8)->willReturnCallback(function () use ($page) {
            $page->setData(['page_id' => 8, 'identifier' => 'home', 'store_id' => [0]]);
            return $page;
        });
        $this->pageFactory->method('create')->willReturn($page);

        $result = $this->createRepository()->getById('8');

        $this->assertSame($page, $result);
        $this->assertSame([0 => 's0'], $result->getStoreCode());
    }

    /**
     * An unknown page id throws a "no such entity" exception
     *
     * @return void
     */
    public function testGetByIdOfUnknownPage(): void
    {
        $page = $this->getMockBuilder(Page::class)->disableOriginalConstructor()->onlyMethods(['load'])->getMock();
        $page->expects($this->once())->method('load')->with(404)->willReturnSelf();
        $this->pageFactory->method('create')->willReturn($page);

        $this->expectException(NoSuchEntityException::class);
        $this->createRepository()->getById('404');
    }

    /**
     * The store filter matches the given store ids only ("0" included); without store ids, one page is returned
     *
     * @return void
     */
    public function testGetByIdentifierStoreFilter(): void
    {
        $cases = [
            'all store views' => ['0', [[0], false], null],
            'store views' => ['1,2', [[1, 2], false], null],
            'null' => [null, null, 1],
            'empty' => ['', null, 1],
        ];
        foreach ($cases as $name => [$storeIds, $storeFilter, $pageSize]) {
            $calls = ['filter' => [], 'store' => null, 'size' => null];
            $collection = $this->createStub(PageCollection::class);
            $collection->method('addFieldToFilter')->willReturnCallback(
                function ($field, $condition) use (&$calls, $collection) {
                    $calls['filter'][$field] = $condition;
                    return $collection;
                }
            );
            $collection->method('addStoreFilter')->willReturnCallback(
                function ($store, $withAdmin) use (&$calls, $collection) {
                    $calls['store'] = [$store, $withAdmin];
                    return $collection;
                }
            );
            $collection->method('setPageSize')->willReturnCallback(function ($size) use (&$calls, $collection) {
                $calls['size'] = $size;
                return $collection;
            });
            $collection->method('getItems')->willReturn([
                $this->createPage(['page_id' => 8, 'identifier' => 'home', 'store_id' => [1]]),
            ]);
            $collection->method('getSize')->willReturn(1);
            $this->collectionFactory = $this->createStub(PageCollectionFactory::class);
            $this->collectionFactory->method('create')->willReturn($collection);

            $results = $this->createRepository()->getByIdentifier('home', $storeIds);

            $this->assertSame(['identifier' => ['eq' => 'home']], $calls['filter'], $name);
            $this->assertSame($storeFilter, $calls['store'], $name);
            $this->assertSame($pageSize, $calls['size'], $name);
            $item = $results->getItems()[0];
            $this->assertSame(8, $item->getId(), $name);
            $this->assertSame('home', $item->getData('identifier'), $name);
            $this->assertSame([1 => 's1'], $item->getStoreCode(), $name);
            $this->assertSame(1, $results->getTotalCount(), $name);
        }
    }

    /**
     * The list applies the search criteria and returns every page populated from its data, with store codes
     *
     * @return void
     */
    public function testGetList(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $pageData = ['page_id' => 8, 'identifier' => 'home', 'store_id' => [1, 2]];
        $collection = $this->createStub(PageCollection::class);
        $collection->method('getItems')->willReturn([$this->createPage($pageData)]);
        $collection->method('getSize')->willReturn(30);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $this->collectionProcessor->expects($this->once())->method('process')->with($criteria, $collection);
        $this->dataObjectHelper = $this->createMock(DataObjectHelper::class);
        $this->dataObjectHelper->expects($this->once())->method('populateWithArray')
            ->with($this->isInstanceOf(Page::class), $pageData, SutunamPageInterface::class);

        $results = $this->createRepository()->getList($criteria);

        $this->assertSame($criteria, $results->getSearchCriteria());
        $this->assertSame(30, $results->getTotalCount());
        $this->assertCount(1, $results->getItems());
        $this->assertSame(8, $results->getItems()[0]->getId());
        $this->assertSame([1 => 's1', 2 => 's2'], $results->getItems()[0]->getStoreCode());
    }

    /**
     * The list asks the hashes of all its pages at once and sets each one; null when it cannot be computed
     *
     * @return void
     */
    public function testGetListSetsSyncHashOfEveryItem(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(PageCollection::class);
        $collection->method('getItems')->willReturn([
            $this->createPage(['page_id' => 1, 'identifier' => 'a']),
            $this->createPage(['page_id' => 2, 'identifier' => 'b']),
            $this->createPage(['page_id' => 3, 'identifier' => 'c']),
        ]);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createMock(HashProvider::class);
        $this->hashProvider->expects($this->once())->method('getHashes')
            ->with(ApiHelper::CMS_TYPE_PAGE, [1, 2, 3])
            ->willReturn([1 => 'h1', 2 => null, 3 => 'h3']);

        $items = $this->createRepository()->getList($criteria)->getItems();

        $this->assertSame(['h1', null, 'h3'], array_map(static function (Page $page) {
            return $page->getSyncHash();
        }, $items));
    }

    /**
     * An existing page is not saved when overwrite is disabled
     *
     * @return void
     */
    public function testSaveRefusesOverwriteWhenDisabled(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(false);
        $this->resource = $this->createMock(ResourcePage::class);
        $this->resource->expects($this->never())->method('save');

        $this->expectException(CouldNotSaveException::class);
        $this->expectExceptionMessage('The CMS page cannot be overwritten');
        $this->createRepository()->save($this->createPage(['page_id' => 8]));
    }

    /**
     * A new page without store view is saved on the current store, with decoded content and media
     *
     * @return void
     */
    public function testSaveNewPage(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(false);
        $this->configHelper->method('isSyncMedia')->willReturn(true);
        $page = $this->createPage([
            'identifier' => 'home',
            'content' => ContentCodec::MARKER . base64_encode(self::SCRIPT_CONTENT),
            'media' => ['wysiwyg/a.jpg'],
        ]);
        $this->resource = $this->createMock(ResourcePage::class);
        $this->resource->expects($this->once())->method('save')->with($page)
            ->willReturnCallback(function ($object) {
                $this->assertSame(self::SCRIPT_CONTENT, $object->getData('content'), 'Decoded before saving');
                $this->assertCount(1, $this->savedMedia, 'Media saved before the page');
                return $this->resource;
            });

        $this->createRepository(3)->save($page);

        $this->assertSame([3], $page->getStoreId());
        $this->assertSame([['media' => 'wysiwyg/a.jpg']], $this->savedMedia);
    }

    /**
     * An existing page is updated when overwrite is enabled; its store views are kept; media need Sync Media
     *
     * @return void
     */
    public function testSaveExistingPage(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->configHelper->method('isSyncMedia')->willReturn(false);
        $page = $this->createPage(
            ['page_id' => 8, 'store_id' => [1, 2], 'content' => '<p>Plain</p>', 'media' => ['a']]
        );
        $this->resource = $this->createMock(ResourcePage::class);
        $this->resource->expects($this->once())->method('save')->with($page);

        $this->createRepository()->save($page);

        $this->assertSame([1, 2], $page->getStoreId());
        $this->assertSame([1 => 's1', 2 => 's2'], $page->getStoreCode());
        $this->assertSame('<p>Plain</p>', $page->getData('content'));
        $this->assertSame([], $this->savedMedia);
    }

    /**
     * A save failure is thrown as "could not save" with its message
     *
     * @return void
     */
    public function testSaveFailure(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->resource->method('save')->willThrowException(new \RuntimeException('URL key exists'));

        $this->expectException(CouldNotSaveException::class);
        $this->expectExceptionMessage('URL key exists');
        $this->createRepository()->save($this->createPage(['page_id' => 8, 'store_id' => [1]]));
    }

    /**
     * The list answers without hashes when the hashes cannot be read
     *
     * @return void
     */
    public function testGetListLeavesSyncHashNullWhenHashesFail(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(PageCollection::class);
        $collection->method('getItems')->willReturn([
            $this->createPage(['page_id' => 1, 'identifier' => 'a']),
            $this->createPage(['page_id' => 2, 'identifier' => 'b']),
        ]);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createStub(HashProvider::class);
        $this->hashProvider->method('getHashes')->willThrowException(new \RuntimeException('Connection lost'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === ApiHelper::CMS_TYPE_PAGE && $context['exception'] === 'Connection lost';
            })
        );

        $items = $this->createRepository()->getList($criteria)->getItems();

        $this->assertCount(2, $items);
        $this->assertNull($items[0]->getSyncHash());
        $this->assertNull($items[1]->getSyncHash());
    }

    /**
     * Create the repository
     *
     * @param int $currentStoreId
     * @return PageRepository
     */
    private function createRepository(int $currentStoreId = 1): PageRepository
    {
        $dataHelper = $this->createStub(DataHelper::class);
        $dataHelper->method('getStoreCodesByIds')->willReturnCallback(static function ($storeIds): array {
            $codes = [];
            foreach ((array)$storeIds as $storeId) {
                $codes[$storeId] = 's' . $storeId;
            }
            return $codes;
        });
        $dataHelper->method('saveMediaFromRemoteHost')->willReturnCallback(function ($media) {
            $this->savedMedia[] = ['media' => $media];
            return true;
        });
        $searchResultsFactory = $this->createStub(PageSearchResultsInterfaceFactory::class);
        $searchResultsFactory->method('create')->willReturnCallback(static function () {
            return new SearchResults();
        });
        $pageDtoFactory = $this->createStub(PageInterfaceFactory::class);
        $pageDtoFactory->method('create')->willReturnCallback(function () {
            return $this->createPage([]);
        });
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($currentStoreId);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new PageRepository(
            $this->collectionFactory,
            $searchResultsFactory,
            $dataHelper,
            $this->configHelper,
            $pageDtoFactory,
            $this->dataObjectHelper,
            $storeManager,
            $this->resource,
            $this->pageFactory,
            new ContentCodec(
                $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
                new NullLogger()
            ),
            $this->createDisabledHistoryRecorder(),
            $this->createStub(RequesterResolver::class),
            $this->hashProvider,
            $this->logger,
            $this->collectionProcessor
        );
    }

    /**
     * Create a page model with data
     *
     * @param array $data
     * @return Page
     */
    private function createPage(array $data): Page
    {
        /** @var Page $page */
        $page = (new \ReflectionClass(Page::class))->newInstanceWithoutConstructor();
        $page->setData($data);

        return $page;
    }
}
