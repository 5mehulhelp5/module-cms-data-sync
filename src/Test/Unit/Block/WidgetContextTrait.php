<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Block;

use Magento\Backend\Block\Widget\Button\ButtonList;
use Magento\Backend\Block\Widget\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Sutunam\CmsDataSync\Helper\Config;

/**
 * Build a stub admin widget context which records the added buttons and builds readable URLs
 */
trait WidgetContextTrait
{
    /**
     * Buttons added to the button list, by button id
     *
     * @var array<string, array<string, mixed>>
     */
    private $buttons = [];

    /**
     * Create the stub context of an admin widget block
     *
     * @param array<string, mixed> $params request parameters
     * @param bool $canSync whether the admin user is allowed to sync
     * @return Context
     */
    private function createWidgetContext(array $params = [], bool $canSync = true): Context
    {
        $this->buttons = [];
        $this->initObjectManager();

        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static function ($key, $default = null) use ($params) {
                return $params[$key] ?? $default;
            }
        );

        $buttonList = $this->createStub(ButtonList::class);
        $buttonList->method('add')->willReturnCallback(
            function ($buttonId, $data) {
                $this->buttons[$buttonId] = $data;
            }
        );
        $buttonList->method('update')->willReturnCallback(
            function ($buttonId, $key, $value) {
                $this->buttons[$buttonId][$key] = $value;
            }
        );

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getUrlBuilder')->willReturn($this->createUrlBuilder());
        $context->method('getButtonList')->willReturn($buttonList);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static function (string $resource) use ($canSync): bool {
                return $resource !== Config::ACL_RESOURCE_SYNC || $canSync;
            }
        );
        $context->method('getAuthorization')->willReturn($authorization);

        return $context;
    }

    /**
     * Set an object manager returning stubs, used by the optional dependencies of the admin templates
     *
     * @return void
     */
    private function initObjectManager(): void
    {
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            function (string $type) {
                return $this->createStub($type);
            }
        );
        ObjectManager::setInstance($objectManager);
    }

    /**
     * Reset the object manager instance set by the test
     *
     * @return void
     */
    protected function tearDown(): void
    {
        (new \ReflectionProperty(ObjectManager::class, '_instance'))->setValue(null, null);
    }

    /**
     * Create a URL builder returning "route?query" URLs
     *
     * @return UrlInterface
     */
    private function createUrlBuilder(): UrlInterface
    {
        $urlBuilder = $this->createStub(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(
            static function ($route = null, $params = null) {
                return 'https://admin.test/' . $route . ($params ? '?' . http_build_query($params) : '');
            }
        );

        return $urlBuilder;
    }

    /**
     * Create the module config
     *
     * @param bool $isEnabled
     * @return Config
     */
    private function createConfig(bool $isEnabled): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($isEnabled);
        $config->method('getSiteName')->willReturn('Staging');

        return $config;
    }
}
