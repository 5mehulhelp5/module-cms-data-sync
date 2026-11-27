<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Processors\Cms;

use Magento\Cms\Model\Block as BlockModel;
use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\BlockRepository;
use Magento\Cms\Model\ResourceModel\Block as BlockResource;
use Magento\Cms\Model\ResourceModel\Block\Collection;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\Processors\Cms\Block;

/**
 * Tests of the CMS block processor
 */
class BlockTest extends BlockPageTestCase
{
    use BlockPagePullTestsTrait;
    use BlockPagePushTestsTrait;

    /**
     * @inheritDoc
     */
    protected function getProcessorClass(): string
    {
        return Block::class;
    }

    /**
     * @inheritDoc
     */
    protected function getModelClass(): string
    {
        return BlockModel::class;
    }

    /**
     * @inheritDoc
     */
    protected function getResourceClass(): string
    {
        return BlockResource::class;
    }

    /**
     * @inheritDoc
     */
    protected function getRepositoryClass(): string
    {
        return BlockRepository::class;
    }

    /**
     * @inheritDoc
     */
    protected function getFactoryClass(): string
    {
        return BlockFactory::class;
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
        return 'block_id';
    }

    /**
     * @inheritDoc
     */
    protected function getCmsType(): string
    {
        return ApiHelper::CMS_TYPE_BLOCK;
    }

    /**
     * @inheritDoc
     */
    protected function getDataKey(): string
    {
        return 'block';
    }

    /**
     * @inheritDoc
     */
    protected function getEndpoint(): string
    {
        return Block::SUTUNAM_CMS_BLOCK_API_ENDPOINT;
    }

    /**
     * @inheritDoc
     */
    protected function getMessages(): array
    {
        return [
            'load_failed' => 'Fail to load CMS block content',
            'scope_mismatch' => 'Block store scope does not match',
            'no_remote_item' => 'No remote block found with identifier %1',
            'ambiguous' => 'Block store scope does not match',
            'pull_success' => 'Update block identifier %1',
            'none_on_remote' => 'No block exists on remote host %1',
            'list_failed' => 'Cannot get the blocks from remote host %1'
                . ' (no answer or an error, see var/log/cms-sync.log)',
            'config_failed' => 'Fail to retrieve configuration from remote host %1: %2',
            'no_remote_store' => 'No remote store found for block ID %1',
            'script_outside' => 'The block has a script tag outside its content: it cannot be pushed',
            'script_old_remote' => 'The block content has a script tag: the remote host %1 needs CMS Data Sync'
                . ' 1.2.0 or newer to receive it',
            'lookup_failed' => 'Fail to retrieve the remote blocks of identifier %1 from remote host %2',
            'update_success' => 'Update remote block ID %1 successfully',
            'update_failed' => 'Fail to update remote block ID %1 — Reason: %2',
            'create_success' => 'Create new remote block ID %1 successfully',
            'create_failed' => 'Fail to create remote block for my block ID %1 — Reason: %2',
            'pull_line' => 'Pull Block — ID: %1, Status: %2<br>',
            'create_failed_line' => 'Pull Block — Create failed: %1<br>',
            'push_line' => 'Push Block ID %1 – Status: %2.<br>',
            'skip_no_store' => 'Skip - No store view of this block on the remote host',
        ];
    }

    /**
     * The sync type of the recorded statuses is the block type
     *
     * @return void
     */
    public function testStatusesAreRecordedWithBlockType(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'])];

        $this->processor->pullAll();

        $this->assertSame([ApiHelper::CMS_TYPE_BLOCK], array_column($this->recordedOf('result'), 'type'));
    }
}
