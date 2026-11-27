<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block\Adminhtml\Widget;

use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Block\Adminhtml\Widget\Instance;
use Sutunam\CmsDataSync\Test\Unit\Block\WidgetContextTrait;

class InstanceTest extends TestCase
{
    use WidgetContextTrait;

    /**
     * The widget instance grid gets "push all" and "pull all" buttons naming the remote site
     *
     * @return void
     */
    public function testSyncAllButtonsAreAdded(): void
    {
        new Instance($this->createConfig(true), $this->createWidgetContext());

        $cases = ['push_all' => ['push', 'Push all to Staging'], 'pull_all' => ['pull', 'Pull all from Staging']];
        foreach ($cases as $buttonId => [$action, $label]) {
            $this->assertArrayHasKey($buttonId, $this->buttons, $buttonId);
            $button = $this->buttons[$buttonId];
            $this->assertSame($label, (string)$button['label'], $buttonId);
            $this->assertSame('primary', $button['class'], $buttonId);
            $this->assertSame('', $button['on_click'], $buttonId);
            $this->assertSame(
                ['mage-init' => ['Sutunam_CmsDataSync/js/post-action' => [
                    'url' => 'https://admin.test/cms_data_sync/action/syncAll?type=Widget&action=' . $action,
                    'confirmMessage' => 'Are you sure you want to sync all?',
                    'confirmTitle' => 'Confirmation',
                ]]],
                $button['data_attribute'],
                $buttonId
            );
        }
        $this->assertArrayHasKey('add', $this->buttons);
    }

    /**
     * Only the native buttons are added when the module is disabled
     *
     * @return void
     */
    public function testNoSyncButtonWhenDisabled(): void
    {
        new Instance($this->createConfig(false), $this->createWidgetContext());

        $this->assertArrayNotHasKey('push_all', $this->buttons);
        $this->assertArrayNotHasKey('pull_all', $this->buttons);
        $this->assertArrayHasKey('add', $this->buttons);
    }

    /**
     * An admin user who is not allowed to sync gets no sync button: the sync action would refuse it
     *
     * @return void
     */
    public function testNoSyncButtonWithoutSyncPermission(): void
    {
        new Instance($this->createConfig(true), $this->createWidgetContext([], false));

        $this->assertArrayNotHasKey('push_all', $this->buttons);
        $this->assertArrayNotHasKey('pull_all', $this->buttons);
        $this->assertArrayHasKey('add', $this->buttons);
    }
}
