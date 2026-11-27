<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\History;

use Magento\Cms\Model\Block;
use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\Page;
use Magento\Cms\Model\Page\Authorization as PageAuthorization;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\ResourceModel\Block as BlockResource;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Widget\Model\Widget\Instance;
use Magento\Widget\Model\Widget\InstanceFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Model\History\Restorer;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * The mocks of setUp() have expectations in some tests only
 */
#[AllowMockObjectsWithoutExpectations]
class RestorerTest extends TestCase
{
    private const CURRENT = ['fields' => ['identifier' => 'footer', 'content' => 'current'], 'store_ids' => [0]];

    /**
     * @var HistoryRecorder&MockObject
     */
    private $recorder;

    /**
     * @var SnapshotReader&MockObject
     */
    private $reader;

    /**
     * @var AdapterInterface&MockObject
     */
    private $connection;

    /**
     * @var Block&MockObject
     */
    private $block;

    /**
     * @var Page&MockObject
     */
    private $page;

    /**
     * @var PageAuthorization&MockObject
     */
    private $pageAuthorization;

    /**
     * @var Instance&MockObject
     */
    private $widget;

    /**
     * @var DataHelper&MockObject
     */
    private $dataHelper;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * Set up the mocks: the history is enabled, store views 0 and 1 exist, items 4 exist
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->recorder = $this->createMock(HistoryRecorder::class);
        $this->recorder->method('isEnabled')->willReturn(true);
        $this->reader = $this->createMock(SnapshotReader::class);
        $this->reader->method('isSupported')->willReturnCallback(
            fn (string $type) => in_array($type, [ApiHelper::CMS_TYPE_BLOCK, ApiHelper::CMS_TYPE_PAGE, 'Widget'], true)
        );
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->block = $this->createMock(Block::class);
        $this->block->method('getId')->willReturn(4);
        $this->page = $this->createMock(Page::class);
        $this->page->method('getId')->willReturn(4);
        $this->pageAuthorization = $this->createMock(PageAuthorization::class);
        $this->widget = $this->createMock(Instance::class);
        $this->widget->method('getId')->willReturn(4);
        $this->dataHelper = $this->createMock(DataHelper::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * Create the restorer
     *
     * @return Restorer
     */
    private function createRestorer(): Restorer
    {
        $historyResource = $this->createStub(HistoryResource::class);
        $historyResource->method('getConnection')->willReturn($this->connection);
        $blockFactory = $this->createStub(BlockFactory::class);
        $blockFactory->method('create')->willReturn($this->block);
        $pageFactory = $this->createStub(PageFactory::class);
        $pageFactory->method('create')->willReturn($this->page);
        $widgetFactory = $this->createStub(InstanceFactory::class);
        $widgetFactory->method('create')->willReturn($this->widget);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([
            0 => $this->createStub(StoreInterface::class),
            1 => $this->createStub(StoreInterface::class),
        ]);

        return new Restorer(
            $this->recorder,
            $this->reader,
            $historyResource,
            $blockFactory,
            $this->createStub(BlockResource::class),
            $pageFactory,
            $this->createStub(PageResource::class),
            $this->pageAuthorization,
            $widgetFactory,
            $this->createStub(\Magento\Widget\Model\ResourceModel\Widget\Instance::class),
            $storeManager,
            $this->dataHelper,
            new Json(),
            $this->logger
        );
    }

    /**
     * Create a history row
     *
     * @param string $type
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function entry(string $type, array $snapshot): array
    {
        return [
            HistoryResource::HISTORY_ID => 10,
            HistoryResource::ENTITY_TYPE => $type,
            HistoryResource::ENTITY_ID => '4',
            HistoryResource::IDENTIFIER => 'footer',
            HistoryResource::SNAPSHOT => json_encode($snapshot),
        ];
    }

    /**
     * A block gets the data and the existing store views of the version, after its current content is kept,
     * both in one transaction
     *
     * @return void
     */
    public function testRestoreBlock(): void
    {
        $this->reader->method('read')->willReturn(self::CURRENT);
        $this->block->expects($this->once())->method('addData')->with(['identifier' => 'footer', 'content' => 'old']);
        $this->block->expects($this->exactly(2))->method('setData')
            ->willReturnCallback(function (string $key, $value) {
                $this->assertContains($key, ['store_id', 'stores']);
                $this->assertSame([1], $value);
                return $this->block;
            });
        $calls = [];
        $this->connection->method('beginTransaction')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'begin';
            return $this->connection;
        });
        $this->recorder->expects($this->once())->method('keep')
            ->with(ApiHelper::CMS_TYPE_BLOCK, 4, self::CURRENT, HistoryRecorder::ACTION_RESTORE, 'admin')
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'keep';
            });
        $this->block->expects($this->once())->method('save')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'save';
            return $this->block;
        });
        $this->connection->method('commit')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'commit';
            return $this->connection;
        });

        $result = $this->createRestorer()->restore(
            // Store view 9 was deleted since the version
            $this->entry(ApiHelper::CMS_TYPE_BLOCK, [
                'fields' => ['identifier' => 'footer', 'content' => 'old'],
                'store_ids' => [1, 9],
            ]),
            'admin'
        );

        $this->assertSame(
            ['entity_type' => 'Block', 'entity_id' => 4, 'identifier' => 'footer', 'restored' => true],
            $result
        );
        $this->assertSame(['begin', 'keep', 'save', 'commit'], $calls);
    }

    /**
     * A page restore needs the "Edit Page Design" right to change the design: nothing is changed without it
     *
     * @return void
     */
    public function testRestorePageChecksDesignRight(): void
    {
        $this->reader->method('read')->willReturn(self::CURRENT);
        $this->pageAuthorization->expects($this->once())->method('authorizeFor')->with($this->page)
            ->willThrowException(new AuthorizationException(__('Design not allowed')));
        $this->recorder->expects($this->never())->method('keep');
        $this->page->expects($this->never())->method('save');

        $this->expectException(AuthorizationException::class);
        $this->createRestorer()->restore(
            $this->entry(ApiHelper::CMS_TYPE_PAGE, ['fields' => ['page_layout' => 'empty'], 'store_ids' => [0]]),
            'admin'
        );
    }

    /**
     * A widget instance gets the data, the existing store views and the page groups of the version
     *
     * @return void
     */
    public function testRestoreWidget(): void
    {
        $groups = [['page_group' => 'all_pages', 'layout_handle' => 'default']];
        $this->reader->method('read')->willReturn(self::CURRENT);
        $this->dataHelper->expects($this->once())->method('formatPageGroupsToSave')->with($groups)
            ->willReturn(['formatted']);
        $this->widget->expects($this->once())->method('addData')->with(['title' => 'Old', 'store_ids' => '0']);
        $this->widget->expects($this->once())->method('setData')->with('page_groups', ['formatted']);
        $this->recorder->expects($this->once())->method('keep');
        $this->widget->expects($this->once())->method('save');

        $result = $this->createRestorer()->restore(
            $this->entry('Widget', ['fields' => ['title' => 'Old', 'store_ids' => '0,9'], 'page_groups' => $groups]),
            'admin'
        );

        $this->assertTrue($result['restored']);
    }

    /**
     * A version equal to the current content changes nothing
     *
     * @return void
     */
    public function testVersionAlreadyCurrentChangesNothing(): void
    {
        $this->reader->method('read')->willReturn(self::CURRENT);
        $this->recorder->expects($this->never())->method('keep');
        $this->block->expects($this->never())->method('save');

        $result = $this->createRestorer()->restore($this->entry(ApiHelper::CMS_TYPE_BLOCK, self::CURRENT), 'admin');

        $this->assertFalse($result['restored']);
    }

    /**
     * A save error rolls back the kept version, is logged, and is shown without its technical message
     *
     * @return void
     */
    public function testSaveErrorIsRolledBackAndLogged(): void
    {
        $this->reader->method('read')->willReturn(self::CURRENT);
        $this->block->method('save')->willThrowException(new \RuntimeException('SQLSTATE[23000]'));
        $this->connection->expects($this->once())->method('rollBack');
        $this->connection->expects($this->never())->method('commit');
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('SQLSTATE[23000]'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The version cannot be restored. Please see the log.');
        $this->createRestorer()->restore(
            $this->entry(ApiHelper::CMS_TYPE_BLOCK, ['fields' => ['content' => 'old'], 'store_ids' => [0]]),
            'admin'
        );
    }

    /**
     * When the current content cannot be kept, the item is not changed
     *
     * @return void
     */
    public function testKeepErrorDoesNotChangeItem(): void
    {
        $this->reader->method('read')->willReturn(self::CURRENT);
        $this->recorder->method('keep')->willThrowException(new \RuntimeException('db down'));
        $this->block->expects($this->never())->method('save');
        $this->connection->expects($this->once())->method('rollBack');

        $this->expectException(LocalizedException::class);
        $this->createRestorer()->restore(
            $this->entry(ApiHelper::CMS_TYPE_BLOCK, ['fields' => ['content' => 'old'], 'store_ids' => [0]]),
            'admin'
        );
    }

    /**
     * Errors before any change: each one is readable and nothing is saved
     *
     * @return void
     */
    public function testErrors(): void
    {
        $version = ['fields' => ['content' => 'old'], 'store_ids' => [0]];
        $this->block->expects($this->never())->method('save');
        $this->recorder->expects($this->never())->method('keep');
        $this->reader->method('read')->willReturnCallback(function (string $type, int $id) {
            if ($type === ApiHelper::CMS_TYPE_PAGE) {
                throw new \RuntimeException('db down');
            }
            return $id === 4 ? self::CURRENT : null;
        });
        $disabledRecorder = $this->createStub(HistoryRecorder::class);
        $disabledRecorder->method('isEnabled')->willReturn(false);

        $cases = [
            'unknown type' => [$this->entry('Product', $version), 'cannot be restored'],
            'unreadable version' => [
                [HistoryResource::ENTITY_TYPE => 'Block', HistoryResource::ENTITY_ID => 4,
                    HistoryResource::SNAPSHOT => '{bad'],
                'cannot be read',
            ],
            'deleted item' => [
                [HistoryResource::ENTITY_TYPE => 'Block', HistoryResource::ENTITY_ID => 5,
                    HistoryResource::SNAPSHOT => json_encode($version)],
                'The CMS block with ID 5 no longer exists.',
            ],
            'unreadable current content' => [$this->entry(ApiHelper::CMS_TYPE_PAGE, $version), 'cannot be kept'],
            'deleted store views' => [
                $this->entry(ApiHelper::CMS_TYPE_BLOCK, ['fields' => ['content' => 'old'], 'store_ids' => [9]]),
                'The store views of this version no longer exist.',
            ],
        ];
        foreach ($cases as $name => [$entry, $message]) {
            try {
                $this->createRestorer()->restore($entry, 'admin');
                $this->fail($name . ': no exception');
            } catch (LocalizedException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $name);
            }
        }

        $this->recorder = $disabledRecorder;
        try {
            $this->createRestorer()->restore($this->entry(ApiHelper::CMS_TYPE_BLOCK, $version), 'admin');
            $this->fail('disabled history: no exception');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('The sync history is disabled', $e->getMessage());
        }
    }
}
