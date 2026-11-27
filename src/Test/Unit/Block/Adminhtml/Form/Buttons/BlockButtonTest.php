<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block\Adminhtml\Form\Buttons;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Block\Adminhtml\Form\Buttons\BlockButton;
use Sutunam\CmsDataSync\Test\Unit\Block\WidgetContextTrait;

class BlockButtonTest extends TestCase
{
    use WidgetContextTrait;

    /**
     * Create the button for the edited block
     *
     * @param bool $isEnabled
     * @param string $action
     * @param int|null $blockId id of the edited block, null for a new block
     * @return BlockButton
     */
    private function createButton(bool $isEnabled, string $action, ?int $blockId): BlockButton
    {
        $repository = $this->createStub(BlockRepositoryInterface::class);
        if ($blockId === null) {
            $repository->method('getById')->willThrowException(new NoSuchEntityException(__('Not found')));
        } else {
            $block = $this->createStub(BlockInterface::class);
            $block->method('getId')->willReturn($blockId);
            $repository->method('getById')->willReturnMap([[(string)$blockId, $block]]);
        }

        return new BlockButton(
            $this->createWidgetContext($blockId === null ? [] : ['block_id' => (string)$blockId]),
            $repository,
            $this->createConfig($isEnabled),
            $this->createStub(LoggerInterface::class),
            ['type' => 'Block', 'action' => $action]
        );
    }

    /**
     * The button of an existing block names the remote site and links to the sync of the block
     *
     * @return void
     */
    public function testButtonOfExistingBlock(): void
    {
        $cases = ['pull' => 'Pull from Staging', 'push' => 'Push to Staging'];

        foreach ($cases as $action => $label) {
            $data = $this->createButton(true, $action, 12)->getButtonData();

            $this->assertSame($label, (string)$data['label'], $action);
            $this->assertSame('', $data['on_click'], $action);
            $this->assertSame(
                ['mage-init' => ['Sutunam_CmsDataSync/js/post-action' => [
                    'url' => 'https://admin.test/cms_data_sync/action/sync?type=Block&action=' . $action . '&id=12',
                    'confirmMessage' => $action === 'pull'
                        ? 'Pull this item from Staging? Its content here will be replaced.'
                        : 'Push this item to Staging? Its content on Staging will be replaced.',
                    'confirmTitle' => 'Confirmation',
                ]]],
                $data['data_attribute'],
                $action
            );
            $this->assertSame(0, $data['sort_order'], $action);
        }
    }

    /**
     * There is no button for a new block or when the module is disabled
     *
     * @return void
     */
    public function testNoButton(): void
    {
        $this->assertEmpty($this->createButton(true, 'pull', null)->getButtonData(), 'new block');
        $this->assertSame([], $this->createButton(false, 'pull', 12)->getButtonData(), 'module disabled');
    }

    /**
     * There is no button for an admin user who is not allowed to sync
     *
     * @return void
     */
    public function testNoButtonWithoutPermission(): void
    {
        $item = $this->createStub(BlockInterface::class);
        $item->method('getId')->willReturn(7);
        $repository = $this->createStub(BlockRepositoryInterface::class);
        $repository->method('getById')->willReturn($item);

        $button = new BlockButton(
            $this->createWidgetContext(['block_id' => '7'], false),
            $repository,
            $this->createConfig(true),
            $this->createStub(LoggerInterface::class),
            ['type' => 'Block', 'action' => 'push']
        );

        $this->assertEmpty($button->getButtonData());
    }
}
