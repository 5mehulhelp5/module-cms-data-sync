<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Data;

use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Api\Data\BlockInterface;
use Sutunam\CmsDataSync\Api\Data\PageInterface;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceInterface;
use Sutunam\CmsDataSync\Api\Data\WidgetInstancePageInterface;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceSearchResultsInterface;
use Sutunam\CmsDataSync\Model\Block;
use Sutunam\CmsDataSync\Model\Page;
use Sutunam\CmsDataSync\Model\WidgetInstance;
use Sutunam\CmsDataSync\Model\WidgetInstancePage;
use Sutunam\CmsDataSync\Model\WidgetInstanceSearchResults;

/**
 * Getters and setters of the data models exchanged by the sync Web API
 */
class DataModelTest extends TestCase
{
    /**
     * Block store ids, store codes and media round-trip through their data keys
     *
     * @return void
     */
    public function testBlock(): void
    {
        /** @var Block $block */
        $block = $this->createModel(Block::class);

        $this->assertNull($block->getStoreId());
        $this->assertSame($block, $block->setStoreId([0, 1]));
        $this->assertSame($block, $block->setStoreCode([1 => 'default']));
        $this->assertSame($block, $block->setMedia(['wysiwyg/a.jpg']));

        $this->assertSame([0, 1], $block->getStoreId());
        $this->assertSame([1 => 'default'], $block->getStoreCode());
        $this->assertSame(['wysiwyg/a.jpg'], $block->getMedia());
        $this->assertSame(
            ['store_id' => [0, 1], 'store_code' => [1 => 'default'], 'media' => ['wysiwyg/a.jpg']],
            $block->getData()
        );
        $this->assertSame([0, 1], $block->getStores(), 'Saved by the CMS resource model as its store views');
        $this->assertSame(
            ['store_id', 'store_code', 'media'],
            [BlockInterface::STORE_ID, BlockInterface::STORE_CODE, BlockInterface::MEDIA]
        );
    }

    /**
     * Page store ids, store codes and media round-trip through their data keys
     *
     * @return void
     */
    public function testPage(): void
    {
        /** @var Page $page */
        $page = $this->createModel(Page::class);

        $this->assertNull($page->getMedia());
        $this->assertSame($page, $page->setStoreId([2]));
        $this->assertSame($page, $page->setStoreCode([2 => 'fr']));
        $this->assertSame($page, $page->setMedia(['wysiwyg/b.jpg']));

        $this->assertSame([2], $page->getStoreId());
        $this->assertSame([2 => 'fr'], $page->getStoreCode());
        $this->assertSame(['wysiwyg/b.jpg'], $page->getMedia());
        $this->assertSame([2], $page->getStores());
        $this->assertSame(
            ['store_id', 'store_code', 'media', 'image'],
            [PageInterface::STORE_ID, PageInterface::STORE_CODE, PageInterface::MEDIA, PageInterface::IMAGE]
        );
    }

    /**
     * Every widget instance field round-trips through its data key, raw (store ids and parameters are not converted)
     *
     * @return void
     */
    public function testWidgetInstance(): void
    {
        /** @var WidgetInstance $widget */
        $widget = $this->createModel(WidgetInstance::class);
        $values = [
            'InstanceType' => [WidgetInstanceInterface::INSTANCE_TYPE, 'Magento\Cms\Block\Widget\Block'],
            'ThemeId' => [WidgetInstanceInterface::THEME_ID, '4'],
            'ThemeCode' => [WidgetInstanceInterface::THEME_CODE, 'Hyva/default'],
            'StoreIds' => [WidgetInstanceInterface::STORE_IDS, '0,1'],
            'StoreCodes' => [WidgetInstanceInterface::STORE_CODES, ['admin', 'default']],
            'WidgetParameters' => [WidgetInstanceInterface::WIDGET_PARAMETERS, '{"block_id":"3"}'],
            'Identifier' => [WidgetInstanceInterface::IDENTIFIER, 'banner'],
            'Title' => [WidgetInstanceInterface::TITLE, 'Banner'],
            'SortOrder' => [WidgetInstanceInterface::SORT_ORDER, '2'],
            'PageGroups' => [WidgetInstanceInterface::PAGE_GROUPS, [['page_group' => 'all_pages']]],
            'Media' => [WidgetInstanceInterface::MEDIA, ['wysiwyg/a.jpg']],
        ];
        foreach ($values as $name => [$key, $value]) {
            $this->assertSame($widget, $widget->{'set' . $name}($value), $name);
            $this->assertSame($value, $widget->{'get' . $name}(), $name);
            $this->assertSame($value, $widget->getData($key), $name);
        }
    }

    /**
     * Every widget page group field round-trips through its data key
     *
     * @return void
     */
    public function testWidgetInstancePage(): void
    {
        $page = new WidgetInstancePage();
        $values = [
            'PageId' => [WidgetInstancePageInterface::PAGE_ID, '12'],
            'InstanceId' => [WidgetInstancePageInterface::INSTANCE_ID, '3'],
            'PageGroup' => [WidgetInstancePageInterface::PAGE_GROUP, 'pages'],
            'LayoutHandle' => [WidgetInstancePageInterface::LAYOUT_HANDLE, 'cms_index_index'],
            'BlockReference' => [WidgetInstancePageInterface::BLOCK_REFERENCE, 'content'],
            'PageFor' => [WidgetInstancePageInterface::PAGE_FOR, 'all'],
            'Entities' => [WidgetInstancePageInterface::ENTITIES, '1,2'],
            'PageTemplate' => [WidgetInstancePageInterface::PAGE_TEMPLATE, 'widget/static_block/default.phtml'],
        ];
        foreach ($values as $name => [$key, $value]) {
            $this->assertSame($page, $page->{'set' . $name}($value), $name);
            $this->assertSame($value, $page->{'get' . $name}(), $name);
            $this->assertSame($value, $page->getData($key), $name);
        }
    }

    /**
     * The widget search results keep their items and total count
     *
     * @return void
     */
    public function testWidgetInstanceSearchResults(): void
    {
        $results = new WidgetInstanceSearchResults();
        $widget = $this->createModel(WidgetInstance::class);

        $this->assertInstanceOf(WidgetInstanceSearchResultsInterface::class, $results);
        $this->assertSame([], $results->getItems());
        $results->setItems([$widget]);
        $results->setTotalCount(1);
        $this->assertSame([$widget], $results->getItems());
        $this->assertSame(1, $results->getTotalCount());
    }

    /**
     * The content hash of the three item types is null until set, then round-trips through its data key
     *
     * @return void
     */
    public function testSyncHashGetterSetter(): void
    {
        $this->assertSame('sync_hash', BlockInterface::SYNC_HASH);
        $this->assertSame('sync_hash', PageInterface::SYNC_HASH);
        $this->assertSame('sync_hash', WidgetInstanceInterface::SYNC_HASH);

        foreach ([Block::class, Page::class, WidgetInstance::class] as $class) {
            $model = $this->createModel($class);

            $this->assertNull($model->getSyncHash(), $class);
            $this->assertSame($model, $model->setSyncHash('abc123'), $class);
            $this->assertSame('abc123', $model->getSyncHash(), $class);
            $this->assertSame('abc123', $model->getData('sync_hash'), $class);
            $model->setSyncHash(null);
            $this->assertNull($model->getSyncHash(), $class);
        }
    }

    /**
     * Create a model without its dependencies, unused by the tested methods
     *
     * @param string $class
     * @return object
     */
    private function createModel(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
