<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Content;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Model\Content\BlockIdentifierResolver;

#[AllowMockObjectsWithoutExpectations]
class BlockIdentifierResolverTest extends TestCase
{
    /**
     * @var AdapterInterface&MockObject
     */
    private $connection;

    /**
     * @var BlockIdentifierResolver
     */
    private $resolver;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $codes = [0 => 'admin', 1 => 'fr', 2 => 'en'];
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(
            function ($storeId) use ($codes) {
                if (!isset($codes[$storeId])) {
                    throw new NoSuchEntityException(__('Store not found'));
                }

                return $this->createConfiguredMock(StoreInterface::class, ['getCode' => $codes[$storeId]]);
            }
        );
        $this->resolver = new BlockIdentifierResolver($resource, $storeManager);
    }

    public function testPreloadRunsTwoQueries(): void
    {
        $this->connection->expects($this->once())->method('fetchPairs')
            ->willReturn(['1' => 'one', '2' => 'two', '3' => 'three']);
        $this->connection->expects($this->once())->method('fetchAll')->willReturn([
            ['block_id' => '1', 'store_id' => '2'],
            ['block_id' => '1', 'store_id' => '1'],
            ['block_id' => '2', 'store_id' => '0'],
            ['block_id' => '3', 'store_id' => '1'],
        ]);

        $this->resolver->preload([1, 2, 3, 2]);

        $this->assertSame('one|en,fr', $this->resolver->getDescriptor(1));
        $this->assertSame('two|admin', $this->resolver->getDescriptor(2));
        $this->assertSame('three|fr', $this->resolver->getDescriptor(3));
    }

    public function testBlockWithoutStoreLinkHasEmptyStoreCodes(): void
    {
        $this->connection->method('fetchPairs')->willReturn(['4' => 'lonely']);
        $this->connection->method('fetchAll')->willReturn([]);

        $this->assertSame('lonely|', $this->resolver->getDescriptor(4));
    }

    public function testUnknownStoreViewThrows(): void
    {
        $this->connection->method('fetchPairs')->willReturn(['4' => 'promo']);
        $this->connection->method('fetchAll')->willReturn([['block_id' => '4', 'store_id' => '77']]);

        $this->expectException(NoSuchEntityException::class);
        $this->resolver->getDescriptor(4);
    }

    public function testGetDescriptorUsesMemo(): void
    {
        $this->connection->expects($this->once())->method('fetchPairs')->willReturn(['5' => 'promo']);
        $this->connection->expects($this->once())->method('fetchAll')
            ->willReturn([['block_id' => '5', 'store_id' => '1']]);

        $this->assertSame('promo|fr', $this->resolver->getDescriptor(5));
        $this->assertSame('promo|fr', $this->resolver->getDescriptor(5));
    }

    public function testUnknownIdIsNull(): void
    {
        $this->connection->expects($this->once())->method('fetchPairs')->willReturn([]);
        $this->connection->method('fetchAll')->willReturn([]);

        $this->assertNull($this->resolver->getDescriptor(99));
        $this->assertNull($this->resolver->getDescriptor(99));
    }

    public function testPreloadSkipsKnownIds(): void
    {
        $this->connection->expects($this->once())->method('fetchPairs')->willReturn(['1' => 'one']);
        $this->connection->expects($this->once())->method('fetchAll')->willReturn([]);

        $this->resolver->preload([1]);
        $this->resolver->preload([1]);
        $this->resolver->preload([]);
    }

    public function testClearForgetsMemo(): void
    {
        $this->connection->expects($this->exactly(2))->method('fetchPairs')
            ->willReturnOnConsecutiveCalls(['5' => 'promo'], ['5' => 'renamed']);
        $this->connection->method('fetchAll')->willReturn([['block_id' => '5', 'store_id' => '1']]);

        $this->assertSame('promo|fr', $this->resolver->getDescriptor(5));
        $this->resolver->clear();
        $this->assertSame('renamed|fr', $this->resolver->getDescriptor(5));
    }
}
