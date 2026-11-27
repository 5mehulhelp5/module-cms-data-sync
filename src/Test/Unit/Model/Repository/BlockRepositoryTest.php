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
use Magento\Cms\Model\ResourceModel\Block as ResourceBlock;
use Magento\Cms\Model\ResourceModel\Block\Collection as BlockCollection;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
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
use Sutunam\CmsDataSync\Api\Data\BlockInterface as SutunamBlockInterface;
use Sutunam\CmsDataSync\Api\Data\BlockInterfaceFactory;
use Sutunam\CmsDataSync\Api\Data\BlockSearchResultsInterfaceFactory;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\Block;
use Sutunam\CmsDataSync\Model\BlockFactory;
use Sutunam\CmsDataSync\Model\BlockRepository;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\Content\HashProvider;
use Sutunam\CmsDataSync\Test\Unit\Model\History\DisabledHistoryTrait;
use Sutunam\CmsDataSync\Model\History\RequesterResolver;

/**
 * Block repository behind /V1/sync/cmsBlock
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class BlockRepositoryTest extends TestCase
{
    use DisabledHistoryTrait;

    private const SCRIPT_CONTENT = '<script src="https://example.com/a.js"></script><p>Text</p>';

    /**
     * @var BlockCollectionFactory|MockObject
     */
    private $collectionFactory;

    /**
     * @var CollectionProcessorInterface|MockObject
     */
    private $collectionProcessor;

    /**
     * @var ResourceBlock|MockObject
     */
    private $resource;

    /**
     * @var BlockFactory|MockObject
     */
    private $blockFactory;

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
        $this->collectionFactory = $this->createStub(BlockCollectionFactory::class);
        $this->collectionProcessor = $this->createStub(CollectionProcessorInterface::class);
        $this->resource = $this->createStub(ResourceBlock::class);
        $this->blockFactory = $this->createStub(BlockFactory::class);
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
        $this->dataHelper->method('saveMediaFromRemoteHost')->willReturnCallback(function ($media) {
            $this->savedMedia[] = ['media' => $media];
            return true;
        });
    }

    /**
     * A block is loaded by id with its store codes
     *
     * @return void
     */
    public function testGetById(): void
    {
        $block = $this->createBlock([]);
        $this->blockFactory->method('create')->willReturn($block);
        $this->resource->method('load')->willReturnCallback(function ($object, $blockId) {
            $object->setData(['block_id' => $blockId, 'identifier' => 'footer', 'store_id' => [1, 2]]);
            return $this->resource;
        });

        $result = $this->createRepository()->getById('4');

        $this->assertSame($block, $result);
        $this->assertSame('4', $result->getId());
        $this->assertSame([1 => 's1', 2 => 's2'], $result->getStoreCode());
    }

    /**
     * An unknown block id throws a "no such entity" exception
     *
     * @return void
     */
    public function testGetByIdOfUnknownBlock(): void
    {
        $this->blockFactory->method('create')->willReturn($this->createBlock([]));

        $this->expectException(NoSuchEntityException::class);
        $this->createRepository()->getById('404');
    }

    /**
     * Blocks are searched by identifier and store ids, and returned with their id, data and store codes
     *
     * @return void
     */
    public function testGetByIdentifier(): void
    {
        $collection = $this->createMock(BlockCollection::class);
        $filters = [];
        $collection->expects($this->exactly(2))->method('addFieldToFilter')
            ->willReturnCallback(function ($field, $condition) use (&$filters, $collection) {
                $filters[$field] = $condition;
                return $collection;
            });
        $collection->method('getItems')->willReturn([
            $this->createBlock(['block_id' => 3, 'identifier' => 'footer', 'store_id' => [0], 'content' => 'A']),
        ]);
        $collection->method('getSize')->willReturn(1);
        $this->collectionFactory->method('create')->willReturn($collection);

        $results = $this->createRepository()->getByIdentifier('footer', '0,2');

        $this->assertSame(
            ['identifier' => ['eq' => 'footer'], SutunamBlockInterface::STORE_ID => ['in' => ['0', '2']]],
            $filters
        );
        $this->assertSame(1, $results->getTotalCount());
        $item = $results->getItems()[0];
        $this->assertInstanceOf(Block::class, $item);
        $this->assertSame(3, $item->getId());
        $this->assertSame('A', $item->getData('content'));
        $this->assertSame([0 => 's0'], $item->getStoreCode());
    }

    /**
     * The list asks the hashes of all its blocks at once and sets each one; null when it cannot be computed
     *
     * @return void
     */
    public function testGetListSetsSyncHashOfEveryItem(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(BlockCollection::class);
        $collection->method('getItems')->willReturn([
            $this->createBlock(['block_id' => 1, 'identifier' => 'a']),
            $this->createBlock(['block_id' => 2, 'identifier' => 'b']),
            $this->createBlock(['block_id' => 3, 'identifier' => 'c']),
        ]);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createMock(HashProvider::class);
        $this->hashProvider->expects($this->once())->method('getHashes')
            ->with(ApiHelper::CMS_TYPE_BLOCK, [1, 2, 3])
            ->willReturn([1 => 'h1', 2 => null, 3 => 'h3']);

        $items = $this->createRepository()->getList($criteria)->getItems();

        $this->assertSame(['h1', null, 'h3'], array_map(static function (Block $block) {
            return $block->getSyncHash();
        }, $items));
    }

    /**
     * The list answers without hashes when the hashes cannot be read
     *
     * @return void
     */
    public function testGetListLeavesSyncHashNullWhenHashesFail(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(BlockCollection::class);
        $collection->method('getItems')->willReturn([
            $this->createBlock(['block_id' => 1, 'identifier' => 'a']),
            $this->createBlock(['block_id' => 2, 'identifier' => 'b']),
        ]);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->hashProvider = $this->createStub(HashProvider::class);
        $this->hashProvider->method('getHashes')->willThrowException(new \RuntimeException('Connection lost'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === ApiHelper::CMS_TYPE_BLOCK && $context['exception'] === 'Connection lost';
            })
        );

        $items = $this->createRepository()->getList($criteria)->getItems();

        $this->assertCount(2, $items);
        $this->assertNull($items[0]->getSyncHash());
        $this->assertNull($items[1]->getSyncHash());
    }

    /**
     * The list applies the search criteria and returns every block with its store codes
     *
     * @return void
     */
    public function testGetList(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(BlockCollection::class);
        $collection->method('getItems')->willReturn([
            $this->createBlock(['block_id' => 3, 'identifier' => 'a', 'store_id' => [1]]),
            $this->createBlock(['block_id' => 4, 'identifier' => 'b', 'store_id' => [2]]),
        ]);
        $collection->method('getSize')->willReturn(12);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $this->collectionProcessor->expects($this->once())->method('process')->with($criteria, $collection);

        $results = $this->createRepository()->getList($criteria);

        $this->assertSame($criteria, $results->getSearchCriteria());
        $this->assertSame(12, $results->getTotalCount());
        $this->assertSame(['a', 'b'], array_map(static function (Block $block) {
            return $block->getData('identifier');
        }, $results->getItems()));
        $this->assertSame([2 => 's2'], $results->getItems()[1]->getStoreCode());
    }

    /**
     * An existing block is not saved when overwrite is disabled
     *
     * @return void
     */
    public function testSaveRefusesOverwriteWhenDisabled(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(false);
        $this->resource = $this->createMock(ResourceBlock::class);
        $this->resource->expects($this->never())->method('save');

        $this->expectException(CouldNotSaveException::class);
        $this->expectExceptionMessage('The CMS block cannot be overwritten');
        $this->createRepository()->save($this->createBlock(['block_id' => 3, 'store_id' => [1]]));
    }

    /**
     * A new block is saved with its decoded content, store codes and media
     *
     * @return void
     */
    public function testSaveNewBlock(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(false);
        $this->configHelper->method('isSyncMedia')->willReturn(true);
        $block = $this->createBlock([
            'identifier' => 'footer',
            'store_id' => [1, 2],
            'content' => ContentCodec::MARKER . base64_encode(self::SCRIPT_CONTENT),
            'media' => ['wysiwyg/a.jpg', 'wysiwyg/b.jpg'],
        ]);
        $this->resource = $this->createMock(ResourceBlock::class);
        $this->resource->expects($this->once())->method('save')->with($block)
            ->willReturnCallback(function ($object) {
                $this->assertSame(self::SCRIPT_CONTENT, $object->getData('content'), 'Decoded before saving');
                $this->assertCount(2, $this->savedMedia, 'Media saved before the block');
                return $this->resource;
            });

        $this->assertSame($block, $this->createRepository()->save($block));
        $this->assertSame([1 => 's1', 2 => 's2'], $block->getStoreCode());
        $this->assertSame([1, 2], $block->getStoreId());
        $this->assertSame([
            ['media' => 'wysiwyg/a.jpg'],
            ['media' => 'wysiwyg/b.jpg'],
        ], $this->savedMedia);
    }

    /**
     * An existing block is updated when overwrite is enabled; media are not saved when Sync Media is disabled
     *
     * @return void
     */
    public function testSaveExistingBlockWithoutMediaSync(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->configHelper->method('isSyncMedia')->willReturn(false);
        $block = $this->createBlock(['block_id' => 3, 'store_id' => [1], 'media' => ['wysiwyg/a.jpg']]);
        $this->resource = $this->createMock(ResourceBlock::class);
        $this->resource->expects($this->once())->method('save')->with($block);

        $this->createRepository()->save($block);

        $this->assertSame([], $this->savedMedia);
    }

    /**
     * A block without store view is saved on the current store
     *
     * @return void
     */
    public function testSaveWithoutStoreUsesCurrentStore(): void
    {
        $storeCodesArguments = [];
        $this->dataHelper = $this->createStub(DataHelper::class);
        $this->dataHelper->method('getStoreCodesByIds')->willReturnCallback(
            static function ($storeIds) use (&$storeCodesArguments): array {
                $storeCodesArguments[] = $storeIds;
                return [];
            }
        );
        $block = $this->createBlock(['identifier' => 'footer']);

        $this->createRepository(5)->save($block);

        $this->assertSame([5], $block->getStoreId());
        $this->assertSame([], $storeCodesArguments[0]);
    }

    /**
     * A save failure is thrown as "could not save" with its message
     *
     * @return void
     */
    public function testSaveFailure(): void
    {
        $this->configHelper->method('isOverwrite')->willReturn(true);
        $this->resource->method('save')->willThrowException(new \RuntimeException('Duplicate identifier'));

        $this->expectException(CouldNotSaveException::class);
        $this->expectExceptionMessage('Duplicate identifier');
        $this->createRepository()->save($this->createBlock(['block_id' => 3, 'store_id' => [1]]));
    }

    /**
     * Create the repository
     *
     * @param int $currentStoreId
     * @return BlockRepository
     */
    private function createRepository(int $currentStoreId = 1): BlockRepository
    {
        $searchResultsFactory = $this->createStub(BlockSearchResultsInterfaceFactory::class);
        $searchResultsFactory->method('create')->willReturnCallback(static function () {
            return new SearchResults();
        });
        $blockDtoFactory = $this->createStub(BlockInterfaceFactory::class);
        $blockDtoFactory->method('create')->willReturnCallback(function () {
            return $this->createBlock([]);
        });
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($currentStoreId);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new BlockRepository(
            $this->collectionFactory,
            $searchResultsFactory,
            $this->dataHelper,
            $this->configHelper,
            $blockDtoFactory,
            $this->createStub(DataObjectHelper::class),
            $storeManager,
            $this->resource,
            $this->collectionProcessor,
            $this->blockFactory,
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
     * Create a block model with data
     *
     * @param array $data
     * @return Block
     */
    private function createBlock(array $data): Block
    {
        /** @var Block $block */
        $block = (new \ReflectionClass(Block::class))->newInstanceWithoutConstructor();
        $block->setData($data);

        return $block;
    }
}
