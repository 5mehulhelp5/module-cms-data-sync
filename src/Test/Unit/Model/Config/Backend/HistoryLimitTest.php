<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Initial as InitialConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Config\Backend\HistoryLimit;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

class HistoryLimitTest extends TestCase
{
    /**
     * Create the backend model of the setting
     *
     * @param HistoryResource $resource
     * @param LoggerInterface $logger
     * @param string $oldValue
     * @param string $value
     * @return HistoryLimit
     */
    private function createModel(
        HistoryResource $resource,
        LoggerInterface $logger,
        string $oldValue,
        string $value
    ): HistoryLimit {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($oldValue);

        $model = new HistoryLimit(
            $context,
            $this->createStub(Registry::class),
            $config,
            $this->createStub(TypeListInterface::class),
            $resource,
            $logger,
            $this->createInitialConfig('3')
        );
        $model->setData(['path' => 'cms_data_sync/connection/history_limit', 'scope' => 'default', 'value' => $value]);

        return $model;
    }

    /**
     * Create the config.xml defaults with the given default number of versions
     *
     * @param string|null $default null when config.xml has none
     * @return InitialConfig
     */
    private function createInitialConfig(?string $default): InitialConfig
    {
        $initialConfig = $this->createStub(InitialConfig::class);
        $initialConfig->method('getData')->with('default')->willReturn(
            $default === null ? [] : ['cms_data_sync' => ['connection' => ['history_limit' => $default]]]
        );

        return $initialConfig;
    }

    /**
     * "Use system value" deletes the setting: the default number of versions is applied
     *
     * @return void
     */
    public function testUseSystemValuePrunesToTheDefault(): void
    {
        $resource = $this->createMock(HistoryResource::class);
        $resource->expects($this->once())->method('pruneAll')->with(3);

        $this->createModel($resource, $this->createStub(LoggerInterface::class), '10', '10')->afterDelete();
    }

    /**
     * Without a default number of versions, deleting the setting prunes nothing
     *
     * @return void
     */
    public function testDeleteWithoutDefaultPrunesNothing(): void
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $resource = $this->createMock(HistoryResource::class);
        $resource->expects($this->never())->method('pruneAll');

        $model = new HistoryLimit(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            $resource,
            $this->createStub(LoggerInterface::class),
            $this->createInitialConfig(null)
        );
        $model->setData(['path' => 'cms_data_sync/connection/history_limit', 'scope' => 'default', 'value' => '5']);
        $model->afterDelete();
    }

    /**
     * A new number of versions is applied to the versions already kept; an unchanged one does nothing
     *
     * @return void
     */
    public function testNewLimitPrunesKeptVersions(): void
    {
        $resource = $this->createMock(HistoryResource::class);
        $resource->expects($this->once())->method('pruneAll')->with(0);
        $logger = $this->createStub(LoggerInterface::class);

        $this->createModel($resource, $logger, '3', '0')->afterSave();
        $this->createModel($resource, $logger, '3', '3')->afterSave();
    }

    /**
     * An error is logged: the setting is saved anyway
     *
     * @return void
     */
    public function testErrorIsLogged(): void
    {
        $resource = $this->createStub(HistoryResource::class);
        $resource->method('pruneAll')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $this->createModel($resource, $logger, '10', '2')->afterSave();
    }

    /**
     * A value that is not a whole number of 0 or more is refused before it is saved and prunes the history
     *
     * @return void
     */
    public function testInvalidLimitIsRefused(): void
    {
        $resource = $this->createMock(HistoryResource::class);
        $resource->expects($this->never())->method('pruneAll');
        $logger = $this->createStub(LoggerInterface::class);

        foreach (['abc', '-1', '1.5', ''] as $value) {
            try {
                $this->createModel($resource, $logger, '10', $value)->beforeSave();
                $this->fail(sprintf('The value "%s" was accepted', $value));
            } catch (ValidatorException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $model = $this->createModel($resource, $logger, '10', ' 5 ');
        $model->beforeSave();
        $this->assertSame('5', $model->getValue());
    }
}
