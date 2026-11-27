<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block\Adminhtml\Form\Buttons;

use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Block\Adminhtml\Form\Buttons\WidgetButton;
use Sutunam\CmsDataSync\Test\Unit\Block\WidgetContextTrait;

class WidgetButtonTest extends TestCase
{
    use WidgetContextTrait;

    /**
     * Create the button container for the edited widget instance
     *
     * @param bool $isEnabled
     * @param string $action
     * @param array<string, mixed> $params request parameters
     * @return WidgetButton
     */
    private function createButton(bool $isEnabled, string $action, array $params): WidgetButton
    {
        return new WidgetButton(
            $this->createWidgetContext($params),
            $this->createConfig($isEnabled),
            ['type' => 'Widget', 'action' => $action]
        );
    }

    /**
     * The button of an existing widget instance names the remote site and links to the sync of the instance
     *
     * @return void
     */
    public function testButtonOfExistingWidget(): void
    {
        $cases = ['pull' => 'Pull from Staging', 'push' => 'Push to Staging'];

        foreach ($cases as $action => $label) {
            $data = $this->createButton(true, $action, ['instance_id' => '8'])->getButtonData();
            $dataAttribute = ['mage-init' => ['Sutunam_CmsDataSync/js/post-action' => [
                'url' => 'https://admin.test/cms_data_sync/action/sync?type=Widget&action=' . $action . '&id=8',
                'confirmMessage' => $action === 'pull'
                    ? 'Pull this item from Staging? Its content here will be replaced.'
                    : 'Push this item to Staging? Its content on Staging will be replaced.',
                'confirmTitle' => 'Confirmation',
            ]]];

            $this->assertSame($label, (string)$data['label'], $action);
            $this->assertSame('', $data['on_click'], $action);
            $this->assertSame($dataAttribute, $data['data_attribute'], $action);
            $this->assertArrayHasKey('sync' . $action, $this->buttons, $action);
            $this->assertSame($label, (string)$this->buttons['sync' . $action]['label'], $action);
            $this->assertSame($dataAttribute, $this->buttons['sync' . $action]['data_attribute'], $action);
        }
    }

    /**
     * The button data is empty when the module is disabled
     *
     * @return void
     */
    public function testNoButtonDataWhenDisabled(): void
    {
        $this->assertSame([], $this->createButton(false, 'pull', ['instance_id' => '8'])->getButtonData());
    }

    /**
     * No toolbar button is added when the module is disabled
     *
     * @return void
     */
    public function testNoToolbarButtonWhenDisabled(): void
    {
        $this->createButton(false, 'pull', ['instance_id' => '8']);

        $this->assertArrayNotHasKey('syncpull', $this->buttons);
    }

    /**
     * No sync button is added for a new widget instance
     *
     * @return void
     */
    public function testNoButtonForNewWidget(): void
    {
        $this->createButton(true, 'push', []);

        $this->assertArrayNotHasKey('syncpush', $this->buttons);
    }

    /**
     * No sync button is added for an admin user who is not allowed to sync
     *
     * @return void
     */
    public function testNoButtonWithoutPermission(): void
    {
        $button = new WidgetButton(
            $this->createWidgetContext(['instance_id' => '4'], false),
            $this->createConfig(true),
            ['type' => 'Widget', 'action' => 'push']
        );

        $this->assertSame([], $button->getButtonData());
        $this->assertSame([], $this->buttons);
    }
}
