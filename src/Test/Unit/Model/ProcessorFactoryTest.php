<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model;

use Magento\Framework\ObjectManagerInterface;
use Magento\Widget\Model\ResourceModel\Widget\Instance\Collection;
use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\Processors\Cms\Widget;

class ProcessorFactoryTest extends TestCase
{
    /**
     * The processor declared for the CMS type is created with the given arguments
     *
     * @return void
     */
    public function testCreateUsesDeclaredProcessorClass(): void
    {
        $processor = $this->createStub(ProcessorInterface::class);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->expects($this->once())
            ->method('create')
            ->with(Widget::class, ['foo' => 'bar'])
            ->willReturn($processor);

        $factory = new ProcessorFactory($objectManager, [ApiHelper::CMS_TYPE_WIDGET => Widget::class], []);

        $this->assertSame($processor, $factory->create(ApiHelper::CMS_TYPE_WIDGET, ['foo' => 'bar']));
    }

    /**
     * Without arguments, the processor is created with an empty argument list
     *
     * @return void
     */
    public function testCreateWithoutArguments(): void
    {
        $processor = $this->createStub(ProcessorInterface::class);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->expects($this->once())
            ->method('create')
            ->with(Widget::class, [])
            ->willReturn($processor);

        $factory = new ProcessorFactory($objectManager, [ApiHelper::CMS_TYPE_WIDGET => Widget::class], []);

        $this->assertSame($processor, $factory->create(ApiHelper::CMS_TYPE_WIDGET));
    }

    /**
     * Only the declared CMS types have a processor
     *
     * @return void
     */
    public function testHasProcessor(): void
    {
        $factory = new ProcessorFactory(
            $this->createStub(ObjectManagerInterface::class),
            [ApiHelper::CMS_TYPE_WIDGET => Widget::class],
            []
        );

        $cases = [
            ApiHelper::CMS_TYPE_WIDGET => true,
            ApiHelper::CMS_TYPE_PAGE => false,
            'widget' => false,
            '' => false,
        ];
        foreach ($cases as $type => $expected) {
            $this->assertSame($expected, $factory->hasProcessor((string)$type), 'CMS type "' . $type . '"');
        }
    }

    /**
     * A new collection is created by the factory declared for the CMS type, at each call
     *
     * @return void
     */
    public function testGetCollectionCreatesNewCollection(): void
    {
        $first = $this->createStub(Collection::class);
        $second = $this->createStub(Collection::class);
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnOnConsecutiveCalls($first, $second);

        $factory = new ProcessorFactory(
            $this->createStub(ObjectManagerInterface::class),
            [],
            [ApiHelper::CMS_TYPE_WIDGET => $collectionFactory]
        );

        $this->assertSame($first, $factory->getCollection(ApiHelper::CMS_TYPE_WIDGET));
        $this->assertSame($second, $factory->getCollection(ApiHelper::CMS_TYPE_WIDGET));
    }
}
