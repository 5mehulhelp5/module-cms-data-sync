<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Plugin\Model\Widget;

use Magento\Framework\App\RequestFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Widget\Model\Widget\Instance;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Helper\Data;
use Sutunam\CmsDataSync\Plugin\Model\Widget\SavingIdentifier;

class SavingIdentifierTest extends TestCase
{
    /**
     * Create a widget instance model with data, without its dependencies
     *
     * @param array<string, mixed> $data
     * @return Instance
     */
    private function createInstance(array $data): Instance
    {
        /** @var Instance $instance */
        $instance = (new \ReflectionClass(Instance::class))->newInstanceWithoutConstructor();
        $instance->setData($data);

        return $instance;
    }

    /**
     * Create a request factory whose request has the given identifier parameter
     *
     * @param string|null $identifier
     * @return RequestFactory
     */
    private function createRequestFactory(?string $identifier): RequestFactory
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['identifier', null, $identifier]]);
        $factory = $this->createStub(RequestFactory::class);
        $factory->method('create')->willReturn($request);

        return $factory;
    }

    /**
     * An existing identifier is kept
     *
     * @return void
     */
    public function testExistingIdentifierIsKept(): void
    {
        $dataHelper = $this->createMock(Data::class);
        $dataHelper->expects($this->never())->method('generateIdentifier');
        $instance = $this->createInstance(['title' => 'Home banner', 'identifier' => 'home-banner']);

        $plugin = new SavingIdentifier($this->createRequestFactory('posted'), $dataHelper);

        $this->assertSame($instance, $plugin->beforeSave($instance));
        $this->assertSame('home-banner', $instance->getData('identifier'));
    }

    /**
     * The identifier posted by the admin form is used
     *
     * @return void
     */
    public function testPostedIdentifierIsUsed(): void
    {
        $dataHelper = $this->createMock(Data::class);
        $dataHelper->expects($this->never())->method('generateIdentifier');
        $instance = $this->createInstance(['title' => 'Home banner']);

        (new SavingIdentifier($this->createRequestFactory('custom-id'), $dataHelper))->beforeSave($instance);

        $this->assertSame('custom-id', $instance->getData('identifier'));
    }

    /**
     * Without an identifier, one is generated from the title
     *
     * @return void
     */
    public function testIdentifierIsGeneratedFromTitle(): void
    {
        foreach (['no parameter' => null, 'empty parameter' => ''] as $case => $param) {
            $dataHelper = $this->createMock(Data::class);
            $dataHelper->expects($this->once())
                ->method('generateIdentifier')
                ->with('Home banner')
                ->willReturn('home-banner');
            $instance = $this->createInstance(['title' => 'Home banner', 'identifier' => '']);

            (new SavingIdentifier($this->createRequestFactory($param), $dataHelper))->beforeSave($instance);

            $this->assertSame('home-banner', $instance->getData('identifier'), $case);
        }
    }
}
