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
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\Content\BlockIdentifierResolver;
use Sutunam\CmsDataSync\Model\Content\SyncHash;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

#[AllowMockObjectsWithoutExpectations]
class SyncHashTest extends TestCase
{
    private const BLOCK_WIDGET = 'Magento\Cms\Block\Widget\Block';

    /**
     * @var StoreManagerInterface&MockObject
     */
    private $storeManager;

    /**
     * @var BlockIdentifierResolver&MockObject
     */
    private $resolver;

    /**
     * @var int
     */
    private $themeQueries = 0;

    /**
     * @var string
     */
    private $baseUrl = 'https://a.test/';

    /**
     * @var array<int, string>
     */
    private $storeCodes = [0 => 'admin', 1 => 'fr', 2 => 'en', 3 => 'fr'];

    /**
     * @var array<int, string>
     */
    private $identifiers = [5 => 'promo|fr', 9 => 'promo|fr', 7 => 'other|fr', 11 => 'promo|en', 12 => 'promo|en,fr'];

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturnCallback(function ($storeId) {
            if (!isset($this->storeCodes[$storeId])) {
                throw new NoSuchEntityException(__('Store not found'));
            }
            $store = $this->createMock(Store::class);
            $store->method('getCode')->willReturn($this->storeCodes[$storeId]);
            $store->method('getBaseUrl')->willReturnCallback(function () {
                return $this->baseUrl;
            });

            return $store;
        });
        $this->resolver = $this->createMock(BlockIdentifierResolver::class);
        $this->resolver->method('getDescriptor')->willReturnCallback(function (int $blockId) {
            return $this->identifiers[$blockId] ?? null;
        });
    }

    /**
     * Create the tested class, the theme with the code of the given ID
     *
     * @param array<int, string> $themes
     * @return SyncHash
     */
    private function createHash(array $themes = [3 => 'Hyva/default']): SyncHash
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $themeCode = '';
        $select->method('where')->willReturnCallback(
            function ($condition, $value) use ($select, $themes, &$themeCode) {
                $themeCode = $themes[$value] ?? '';

                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnCallback(function () use (&$themeCode) {
            $this->themeQueries++;

            return $themeCode;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new SyncHash($this->storeManager, $resource, $this->resolver);
    }

    /**
     * Snapshot of a block
     *
     * @param array<string, mixed> $fields
     * @param int[] $storeIds
     * @return array<string, mixed>
     */
    private function block(array $fields = [], array $storeIds = [0]): array
    {
        return [
            SnapshotReader::FIELDS => $fields + ['identifier' => 'footer', 'title' => 'Footer', 'content' => 'x'],
            SnapshotReader::STORE_IDS => $storeIds,
        ];
    }

    /**
     * Snapshot of a widget
     *
     * @param array<string, mixed> $fields
     * @param array[] $pageGroups
     * @return array<string, mixed>
     */
    private function widget(array $fields = [], array $pageGroups = []): array
    {
        return [
            SnapshotReader::FIELDS => $fields + [
                'instance_type' => 'Vendor\Widget',
                'theme_id' => 3,
                'title' => 'W',
                'store_ids' => '0',
                'widget_parameters' => '{"a":1}',
                'sort_order' => '0',
            ],
            SnapshotReader::PAGE_GROUPS => $pageGroups,
        ];
    }

    public function testSameBlockOnTwoHostsGivesSameHash(): void
    {
        $hash = $this->createHash();
        $this->baseUrl = 'https://a.test/';
        $a = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => '<a href="https://a.test/x">']));
        $this->baseUrl = 'https://b.test/';
        $b = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => '<a href="https://b.test/x">']));

        $this->assertSame($a, $b);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
    }

    public function testJsonEscapedBaseUrlIsNormalized(): void
    {
        $hash = $this->createHash();
        $this->baseUrl = 'https://a.test/';
        $a = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => '{"u":"https:\/\/a.test\/x"}']));
        $this->baseUrl = 'https://b.test/';
        $b = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => '{"u":"https:\/\/b.test\/x"}']));

        $this->assertSame($a, $b);
    }

    public function testPageBuilderBlockIdIsReplacedByIdentifier(): void
    {
        $hash = $this->createHash();
        $content = '<div data-content-type="block" data-appearance="x" data-element="main" block_id="%d"></div>';
        $five = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 5)]));
        $nine = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 9)]));
        $other = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 7)]));

        $this->assertSame($five, $nine);
        $this->assertNotSame($five, $other);
    }

    public function testSameIdentifierWithDifferentStoreViewsGivesDifferentHash(): void
    {
        $hash = $this->createHash();
        $content = '<div data-content-type="block" block_id="%d"></div>';
        $fr = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 5)]));
        $en = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 11)]));
        $both = $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 12)]));

        $this->assertNotSame($fr, $en);
        $this->assertNotSame($fr, $both);
    }

    public function testWidgetBlockWithDifferentStoreViewsGivesDifferentHash(): void
    {
        $hash = $this->createHash();
        $widget = function (int $blockId): array {
            return $this->widget([
                'instance_type' => self::BLOCK_WIDGET,
                'widget_parameters' => json_encode(['block_id' => (string)$blockId]),
            ]);
        };

        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(5)),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(11))
        );
    }

    public function testUnknownPageBuilderBlockIdIsKept(): void
    {
        $hash = $this->createHash();
        $content = '<div data-content-type="block" block_id="%d"></div>';

        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 100)])),
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 101)]))
        );
    }

    public function testBlockIdOutsidePageBuilderBlockIsKept(): void
    {
        $hash = $this->createHash();
        $content = '<div data-content-type="text" block_id="%d"></div>';

        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 5)])),
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 9)]))
        );
    }

    public function testCmsStaticBlockWidgetBlockIdIsReplaced(): void
    {
        $hash = $this->createHash();
        $widget = function (int $blockId): array {
            return $this->widget([
                'instance_type' => self::BLOCK_WIDGET,
                'widget_parameters' => json_encode(['block_id' => (string)$blockId, 'template' => 't']),
            ]);
        };

        $this->assertSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(5)),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(9))
        );
        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(5)),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(7))
        );
    }

    public function testBlockIdOfAnotherWidgetTypeIsKept(): void
    {
        $hash = $this->createHash();
        $widget = function (int $blockId): array {
            return $this->widget(['widget_parameters' => json_encode(['block_id' => (string)$blockId])]);
        };

        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(5)),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $widget(9))
        );
    }

    public function testWidgetParameterKeyOrderDoesNotMatter(): void
    {
        $hash = $this->createHash();
        $a = $this->widget(['widget_parameters' => '{"a":1,"b":{"x":1,"y":2}}']);
        $b = $this->widget(['widget_parameters' => '{"b":{"y":2,"x":1},"a":1}']);

        $this->assertSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $a),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $b)
        );
    }

    public function testPageGroupOrderDoesNotMatter(): void
    {
        $hash = $this->createHash();
        $one = ['page_group' => 'all_pages', 'layout_handle' => 'default', 'block_reference' => 'content'];
        $two = ['page_group' => 'pages', 'layout_handle' => 'cms_index_index', 'block_reference' => 'sidebar'];

        $this->assertSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget([], [$one, $two])),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget([], [$two, $one]))
        );
        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget([], [$one, $two])),
            $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget([], [$one]))
        );
    }

    public function testWidgetThemeIsComparedByCodeAndStoresFromFields(): void
    {
        $a = $this->createHash([3 => 'Hyva/default'])
            ->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget(['theme_id' => 3, 'store_ids' => '1,2']));
        $b = $this->createHash([8 => 'Hyva/default'])
            ->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget(['theme_id' => 8, 'store_ids' => '2,3']));
        $c = $this->createHash([3 => 'Hyva/default'])
            ->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget(['theme_id' => 3, 'store_ids' => '2']));

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
    }

    public function testStoreViewsComparedByCode(): void
    {
        $hash = $this->createHash();

        $this->assertSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block([], [1])),
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block([], [3]))
        );
        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block([], [1])),
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block([], [2]))
        );
    }

    public function testNullEmptyAndZeroSortOrderAreEqual(): void
    {
        $hash = $this->createHash();
        $hashes = [];
        foreach ([null, '', '0', 0] as $sortOrder) {
            $hashes[] = $hash->calculate(
                ApiHelper::CMS_TYPE_PAGE,
                $this->block(['sort_order' => $sortOrder, 'is_active' => $sortOrder, 'meta_title' => null])
            );
        }

        $this->assertCount(1, array_unique($hashes));
        $this->assertSame(
            $hashes[0],
            $hash->calculate(ApiHelper::CMS_TYPE_PAGE, $this->block(['meta_title' => '']))
        );
    }

    public function testTitleChangeChangesHash(): void
    {
        $hash = $this->createHash();

        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['title' => 'A'])),
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['title' => 'B']))
        );
    }

    public function testTypeIsPartOfHash(): void
    {
        $hash = $this->createHash();

        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block()),
            $hash->calculate(ApiHelper::CMS_TYPE_PAGE, $this->block())
        );
    }

    public function testUnknownStoreViewThrows(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->createHash()->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block([], [42]));
    }

    public function testGetBlockIdsListsPageBuilderAndWidgetBlockIds(): void
    {
        $hash = $this->createHash();
        $content = '<div data-content-type="block" block_id="5"></div><p block_id="8"></p>'
            . '<div data-content-type="block" block_id="9"></div><div data-content-type="block" block_id="5"></div>'
            . '<div data-content-type="block" block_id="footer"></div>';

        $this->assertSame(
            [5, 9],
            $hash->getBlockIds(ApiHelper::CMS_TYPE_PAGE, $this->block(['content' => $content]))
        );
        $this->assertSame(
            [7],
            $hash->getBlockIds(ApiHelper::CMS_TYPE_WIDGET, $this->widget([
                'instance_type' => self::BLOCK_WIDGET,
                'widget_parameters' => '{"block_id":"7"}',
            ]))
        );
        $this->assertSame(
            [],
            $hash->getBlockIds(ApiHelper::CMS_TYPE_WIDGET, $this->widget([
                'widget_parameters' => '{"block_id":"7"}',
            ]))
        );
    }

    public function testNonNumericFirstBlockIdIsNotReplacedByNestedNumericOne(): void
    {
        $hash = $this->createHash();
        $content = '<div data-content-type="block" block_id="footer"><span block_id="%d"></span></div>';

        $this->assertSame([], $hash->getBlockIds(ApiHelper::CMS_TYPE_BLOCK, $this->block([
            'content' => sprintf($content, 5),
        ])));
        $this->assertNotSame(
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 5)])),
            $hash->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => sprintf($content, 7)]))
        );
    }

    public function testInvalidUtf8Throws(): void
    {
        $this->expectException(\JsonException::class);

        $this->createHash()->calculate(ApiHelper::CMS_TYPE_BLOCK, $this->block(['content' => "\xB1\x31"]));
    }

    public function testUnknownTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createHash()->calculate('Product', $this->block());
    }

    public function testThemeCodeIsMemoizedUntilCleared(): void
    {
        $hash = $this->createHash();
        $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget());
        $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget(['title' => 'Other']));

        $this->assertSame(1, $this->themeQueries);

        $this->resolver->expects($this->once())->method('clear');
        $hash->clear();
        $hash->calculate(ApiHelper::CMS_TYPE_WIDGET, $this->widget());

        $this->assertSame(2, $this->themeQueries);
    }
}
