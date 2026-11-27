<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Plugin\Widget\Block\Adminhtml\Widget\Instance\Edit\Tab;

use Magento\Framework\Data\Form;
use Magento\Framework\Data\Form\Element\Fieldset;
use Magento\Widget\Block\Adminhtml\Widget\Instance\Edit\Tab\Main;
use Magento\Widget\Model\Widget\Instance;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Plugin\Widget\Block\Adminhtml\Widget\Instance\Edit\Tab\IdentifierField;

class IdentifierFieldTest extends TestCase
{
    /**
     * An optional identifier field holding the current identifier is added to the main fieldset
     *
     * @return void
     */
    public function testIdentifierFieldIsAdded(): void
    {
        /** @var Instance $widgetInstance */
        $widgetInstance = (new \ReflectionClass(Instance::class))->newInstanceWithoutConstructor();
        $widgetInstance->setData('identifier', 'home-banner');

        $fieldConfig = null;
        $fieldset = $this->createMock(Fieldset::class);
        $fieldset->expects($this->once())
            ->method('addField')
            ->with('identifier', 'text', $this->anything())
            ->willReturnCallback(
                static function ($id, $type, $config) use (&$fieldConfig, $fieldset) {
                    $fieldConfig = $config;
                    return $fieldset;
                }
            );
        $form = $this->createMock(Form::class);
        $form->expects($this->once())->method('getElement')->with('base_fieldset')->willReturn($fieldset);

        $subject = $this->createMock(Main::class);
        $subject->method('getForm')->willReturn($form);
        $subject->method('getWidgetInstance')->willReturn($widgetInstance);
        $subject->expects($this->once())->method('setForm')->with($form);

        $result = (new IdentifierField())->aroundGetFormHtml(
            $subject,
            static function () {
                return '<form/>';
            }
        );

        $this->assertSame('<form/>', $result);
        $this->assertSame('identifier', $fieldConfig['name']);
        $this->assertSame('Identifier', (string)$fieldConfig['label']);
        $this->assertFalse($fieldConfig['required']);
        $this->assertSame('home-banner', $fieldConfig['value']);
        $this->assertSame('If left empty, an identifier will be auto-generated', (string)$fieldConfig['note']);
    }

    /**
     * Without a form the form HTML is rendered unchanged
     *
     * @return void
     */
    public function testWithoutFormNothingIsAdded(): void
    {
        $subject = $this->createMock(Main::class);
        $subject->method('getForm')->willReturn(null);
        $subject->expects($this->never())->method('setForm');

        $result = (new IdentifierField())->aroundGetFormHtml(
            $subject,
            static function () {
                return '';
            }
        );

        $this->assertSame('', $result);
    }
}
