<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block\Adminhtml\Listing\Buttons;

use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Block\Adminhtml\Listing\Buttons\SyncAllCmsButton;
use Sutunam\CmsDataSync\Test\Unit\Block\WidgetContextTrait;

class SyncAllCmsButtonTest extends TestCase
{
    use WidgetContextTrait;

    /**
     * The "sync all" button names the remote site and asks a confirmation before queuing all the items
     *
     * @return void
     */
    public function testButtonQueuesAllItemsAfterConfirmation(): void
    {
        $cases = [
            'pull blocks' => ['Block', 'pull', 'Pull all from Staging'],
            'push pages' => ['Page', 'push', 'Push all to Staging'],
        ];

        foreach ($cases as $case => [$type, $action, $label]) {
            $button = new SyncAllCmsButton(
                $this->createWidgetContext(),
                $this->createConfig(true),
                ['type' => $type, 'action' => $action]
            );
            $data = $button->getButtonData();

            $this->assertSame($label, (string)$data['label'], $case);
            $this->assertSame('primary', $data['class'], $case);
            $this->assertSame('', $data['on_click'], $case);
            $this->assertSame(
                ['mage-init' => ['Sutunam_CmsDataSync/js/post-action' => [
                    'url' => 'https://admin.test/cms_data_sync/action/syncAll?type=' . $type . '&action=' . $action,
                    'confirmMessage' => 'Are you sure you want to sync all?',
                    'confirmTitle' => 'Confirmation',
                ]]],
                $data['data_attribute'],
                $case
            );
        }
    }

    /**
     * There is no button when the module is disabled
     *
     * @return void
     */
    public function testNoButtonWhenDisabled(): void
    {
        $button = new SyncAllCmsButton(
            $this->createWidgetContext(),
            $this->createConfig(false),
            ['type' => 'Block', 'action' => 'pull']
        );

        $this->assertSame([], $button->getButtonData());
    }

    /**
     * There is no button for an admin user who is not allowed to sync
     *
     * @return void
     */
    public function testNoButtonWithoutPermission(): void
    {
        $button = new SyncAllCmsButton(
            $this->createWidgetContext([], false),
            $this->createConfig(true),
            ['type' => 'Block', 'action' => 'push']
        );

        $this->assertSame([], $button->getButtonData());
    }

    /**
     * URLs are built by the admin URL builder
     *
     * @return void
     */
    public function testGetUrl(): void
    {
        $button = new SyncAllCmsButton($this->createWidgetContext(), $this->createConfig(true));

        $this->assertSame('https://admin.test/cms/block?a=1', $button->getUrl('cms/block', ['a' => 1]));
    }
}
