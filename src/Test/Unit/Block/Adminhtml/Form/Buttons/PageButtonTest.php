<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block\Adminhtml\Form\Buttons;

use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Block\Adminhtml\Form\Buttons\PageButton;
use Sutunam\CmsDataSync\Test\Unit\Block\WidgetContextTrait;

class PageButtonTest extends TestCase
{
    use WidgetContextTrait;

    /**
     * Create the button for the edited page
     *
     * @param bool $isEnabled
     * @param string $action
     * @param int|null $pageId id of the edited page, null for a new page
     * @return PageButton
     */
    private function createButton(bool $isEnabled, string $action, ?int $pageId): PageButton
    {
        $repository = $this->createStub(PageRepositoryInterface::class);
        if ($pageId === null) {
            $repository->method('getById')->willThrowException(new NoSuchEntityException(__('Not found')));
        } else {
            $page = $this->createStub(PageInterface::class);
            $page->method('getId')->willReturn($pageId);
            $repository->method('getById')->willReturnMap([[(string)$pageId, $page]]);
        }

        return new PageButton(
            $this->createWidgetContext($pageId === null ? [] : ['page_id' => (string)$pageId]),
            $repository,
            $this->createConfig($isEnabled),
            $this->createStub(LoggerInterface::class),
            ['type' => 'Page', 'action' => $action]
        );
    }

    /**
     * The button of an existing page names the remote site and links to the sync of the page
     *
     * @return void
     */
    public function testButtonOfExistingPage(): void
    {
        $cases = ['pull' => 'Pull from Staging', 'push' => 'Push to Staging'];

        foreach ($cases as $action => $label) {
            $data = $this->createButton(true, $action, 12)->getButtonData();

            $this->assertSame($label, (string)$data['label'], $action);
            $this->assertSame('', $data['on_click'], $action);
            $this->assertSame(
                ['mage-init' => ['Sutunam_CmsDataSync/js/post-action' => [
                    'url' => 'https://admin.test/cms_data_sync/action/sync?type=Page&action=' . $action . '&id=12',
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
     * There is no button for a new page or when the module is disabled
     *
     * @return void
     */
    public function testNoButton(): void
    {
        $this->assertEmpty($this->createButton(true, 'pull', null)->getButtonData(), 'new page');
        $this->assertSame([], $this->createButton(false, 'pull', 12)->getButtonData(), 'module disabled');
    }

    /**
     * There is no button for an admin user who is not allowed to sync
     *
     * @return void
     */
    public function testNoButtonWithoutPermission(): void
    {
        $item = $this->createStub(PageInterface::class);
        $item->method('getId')->willReturn(7);
        $repository = $this->createStub(PageRepositoryInterface::class);
        $repository->method('getById')->willReturn($item);

        $button = new PageButton(
            $this->createWidgetContext(['page_id' => '7'], false),
            $repository,
            $this->createConfig(true),
            $this->createStub(LoggerInterface::class),
            ['type' => 'Page', 'action' => 'push']
        );

        $this->assertEmpty($button->getButtonData());
    }
}
