<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block\Adminhtml\System\Config;

use Magento\Framework\Data\Form\Element\Text;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Block\Adminhtml\System\Config\TestConnection;
use Sutunam\CmsDataSync\Test\Unit\Block\WidgetContextTrait;

class TestConnectionTest extends TestCase
{
    use WidgetContextTrait;

    /**
     * Create the block without its dependencies, with a URL builder and a stubbed template rendering
     *
     * @return TestConnection
     */
    private function createBlock(): TestConnection
    {
        $block = $this->createPartialMock(TestConnection::class, ['_toHtml']);
        $block->expects($this->once())->method('_toHtml')->willReturn('<button/>');
        $property = new \ReflectionProperty(TestConnection::class, '_urlBuilder');
        $property->setValue($block, $this->createUrlBuilder());

        return $block;
    }

    /**
     * Create a config field element
     *
     * @param array<string, mixed> $data
     * @return Text
     */
    private function createElement(array $data): Text
    {
        $element = $this->createPartialMock(Text::class, ['getHtmlId']);
        $element->expects($this->atLeastOnce())
            ->method('getHtmlId')->willReturn('cms_data_sync_connection_test_connection');
        $element->setData($data);

        return $element;
    }

    /**
     * The button gets its label, the test connection URL and the ids of the credential fields
     *
     * @return void
     */
    public function testButtonData(): void
    {
        $block = $this->createBlock();
        $element = $this->createElement(['original_data' => ['button_label' => 'Test Connection']]);

        $html = (new \ReflectionMethod(TestConnection::class, '_getElementHtml'))->invoke($block, $element);

        $this->assertSame('<button/>', $html);
        $this->assertSame('Test Connection', (string)$block->getData('button_label'));
        $this->assertSame('cms_data_sync_connection_test_connection', $block->getData('html_id'));
        $this->assertSame('https://admin.test/cms_data_sync/action/testConnection', $block->getData('ajax_url'));
        $this->assertSame(
            [
                'url' => 'cms_data_sync_connection_site_url',
                'username' => 'cms_data_sync_connection_username',
                'password' => 'cms_data_sync_connection_password',
            ],
            json_decode(stripslashes($block->getData('field_mapping')), true)
        );
    }

    /**
     * The button is rendered without scope label nor "use default/website" checkbox
     *
     * @return void
     */
    public function testRenderWithoutScopeOptions(): void
    {
        $block = $this->createBlock();
        $element = $this->createElement([
            'original_data' => ['button_label' => 'Test Connection'],
            'scope' => 'website',
            'can_use_website_value' => true,
            'can_use_default_value' => true,
        ]);

        $html = $block->render($element);

        $this->assertStringContainsString('<button/>', $html);
        $this->assertStringNotContainsString('checkbox', $html);
        $this->assertNull($element->getData('scope'));
        $this->assertNull($element->getData('can_use_website_value'));
        $this->assertNull($element->getData('can_use_default_value'));
    }
}
