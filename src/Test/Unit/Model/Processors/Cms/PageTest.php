<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Processors\Cms;

use Magento\Cms\Model\Page as PageModel;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\PageRepository;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Cms\Model\ResourceModel\Page\Collection;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\Processors\Cms\Page;

/**
 * Tests of the CMS page processor
 */
class PageTest extends BlockPageTestCase
{
    use BlockPagePullTestsTrait;
    use BlockPagePushTestsTrait;

    /**
     * @inheritDoc
     */
    protected function getProcessorClass(): string
    {
        return Page::class;
    }

    /**
     * @inheritDoc
     */
    protected function getModelClass(): string
    {
        return PageModel::class;
    }

    /**
     * @inheritDoc
     */
    protected function getResourceClass(): string
    {
        return PageResource::class;
    }

    /**
     * @inheritDoc
     */
    protected function getRepositoryClass(): string
    {
        return PageRepository::class;
    }

    /**
     * @inheritDoc
     */
    protected function getFactoryClass(): string
    {
        return PageFactory::class;
    }

    /**
     * @inheritDoc
     */
    protected function getCollectionClass(): string
    {
        return Collection::class;
    }

    /**
     * @inheritDoc
     */
    protected function getCollectionFactoryClass(): string
    {
        return CollectionFactory::class;
    }

    /**
     * @inheritDoc
     */
    protected function getIdField(): string
    {
        return 'page_id';
    }

    /**
     * @inheritDoc
     */
    protected function getCmsType(): string
    {
        return ApiHelper::CMS_TYPE_PAGE;
    }

    /**
     * @inheritDoc
     */
    protected function getDataKey(): string
    {
        return 'page';
    }

    /**
     * @inheritDoc
     */
    protected function getEndpoint(): string
    {
        return Page::SUTUNAM_CMS_PAGE_API_ENDPOINT;
    }

    /**
     * @inheritDoc
     */
    protected function getMessages(): array
    {
        return [
            'load_failed' => 'Fail to load CMS page content',
            'scope_mismatch' => 'Page store scope does not match',
            'no_remote_item' => 'No unique remote page found for identifier %1',
            'ambiguous' => 'No unique remote page found for identifier %1',
            'pull_success' => 'Pull successfully',
            'none_on_remote' => 'No remote page exists on host %1',
            'list_failed' => 'Cannot get the pages from remote host %1'
                . ' (no answer or an error, see var/log/cms-sync.log)',
            'config_failed' => 'Fail to retrieve configuration from remote host %1: %2',
            'no_remote_store' => 'No remote store found for page ID %1',
            'script_outside' => 'The page has a script tag outside its content: it cannot be pushed',
            'script_old_remote' => 'The page content has a script tag: the remote host %1 needs CMS Data Sync'
                . ' 1.2.0 or newer to receive it',
            'lookup_failed' => 'Fail to retrieve the remote pages of identifier %1 from remote host %2',
            'update_success' => 'Update remote page ID: %1 successfully',
            'update_failed' => 'Fail to update remote page ID %1 — Reason: %2',
            'create_success' => 'Create new remote page ID %1 successfully',
            'create_failed' => 'Fail to create remote page for my page ID %1 — Reason: %2',
            'pull_line' => 'Pull Page — ID: %1, Status: %2<br>',
            'create_failed_line' => 'Pull Page — Create failed: %1<br>',
            'push_line' => 'Push Page — ID: %1, Status: %2',
            'skip_no_store' => 'Skip - No store view of this page on the remote host',
        ];
    }

    /**
     * The sync type of the recorded statuses is the page type
     *
     * @return void
     */
    public function testStatusesAreRecordedWithPageType(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'])];

        $this->processor->pullAll();

        $this->assertSame([ApiHelper::CMS_TYPE_PAGE], array_column($this->recordedOf('result'), 'type'));
    }

    /**
     * The push sends the layout, meta data and design fields of the page
     *
     * @return void
     */
    public function testPushSendsPageFields(): void
    {
        $this->addLocalItem(10, [1], [
            'page_layout' => '1column',
            'meta_title' => 'Meta title',
            'meta_keywords' => 'keywords',
            'meta_description' => 'Meta description',
            'content_heading' => 'Heading',
            'sort_order' => '2',
            'custom_theme' => '3',
        ]);

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertCount(1, $this->requests);
        $page = $this->requests[0]['data']['page'];
        $this->assertSame('1column', $page['page_layout']);
        $this->assertSame('Meta title', $page['meta_title']);
        $this->assertSame('keywords', $page['meta_keywords']);
        $this->assertSame('Meta description', $page['meta_description']);
        $this->assertSame('Heading', $page['content_heading']);
        $this->assertSame('2', $page['sort_order']);
        $this->assertSame('3', $page['custom_theme']);
    }
}
