<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Controller\Adminhtml\Action;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Ui\Component\MassAction\Filter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Controller\Adminhtml\Action\MassSync;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\Queue\SyncRequestMessages;
use Sutunam\CmsDataSync\Test\Unit\Controller\BackendContextTrait;

class MassSyncTest extends TestCase
{
    use BackendContextTrait;

    private const REFERER = ['url', 'https://admin.test/referer'];

    /**
     * Create a filter returning a selection with the given ids
     *
     * @param int[]|string[] $ids
     * @return Filter
     */
    private function createFilter(array $ids): Filter
    {
        $selection = $this->createStub(AbstractCollection::class);
        $selection->method('getAllIds')->willReturn($ids);
        $filter = $this->createStub(Filter::class);
        $filter->method('getCollection')->willReturn($selection);

        return $filter;
    }

    /**
     * Create the module settings
     *
     * @param bool $isOverwrite
     * @return ConfigHelper
     */
    private function createConfig(bool $isOverwrite = true): ConfigHelper
    {
        $config = $this->createStub(ConfigHelper::class);
        $config->method('isOverwrite')->willReturn($isOverwrite ? '1' : '0');

        return $config;
    }

    /**
     * Without "Overwrite Existing Data", a pull of the selected items is not queued: each one would be skipped
     *
     * @return void
     */
    public function testPullWithoutOverwriteQueuesNothing(): void
    {
        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturn(true);
        $publisher->expects($this->never())->method('publish');

        $controller = new MassSync(
            $this->createContext(['type' => 'Block', 'action' => 'pull', 'ids' => ['1']]),
            $this->createStub(Filter::class),
            $this->createStub(ProcessorFactory::class),
            $publisher,
            $this->createStub(SyncRequestMessages::class),
            $this->createStub(LoggerInterface::class),
            $this->createConfig(false)
        );
        $controller->execute();

        $this->assertSame([[
            'notice',
            'Nothing to pull: "Overwrite Existing Data" is disabled, so the selected items are not changed.'
        ]], $this->messages);
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }

    /**
     * An invalid type/action shows an error and queues nothing
     *
     * @return void
     */
    public function testInvalidRequestQueuesNothing(): void
    {
        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->expects($this->once())->method('isValidRequest')->with('Block', 'sync')->willReturn(false);
        $publisher->expects($this->never())->method('publish');
        $filter = $this->createMock(Filter::class);
        $filter->expects($this->never())->method('getCollection');

        $controller = new MassSync(
            $this->createContext(['type' => 'Block', 'action' => 'sync', 'ids' => ['1']]),
            $filter,
            $this->createStub(ProcessorFactory::class),
            $publisher,
            $this->createStub(SyncRequestMessages::class),
            $this->createStub(LoggerInterface::class),
            $this->createConfig()
        );
        $controller->execute();

        $this->assertSame([['error', 'An error occurred. Please try again']], $this->messages);
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }

    /**
     * Ids posted by the legacy widget grid are queued as integers without using the UI filter
     *
     * @return void
     */
    public function testPostedIdsAreQueued(): void
    {
        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturn(true);
        $publisher->expects($this->once())
            ->method('publish')
            ->with('Widget', 'pull', [3, 4], 5, 'john', 'fr_FR')
            ->willReturn(['queued' => true, 'items' => 2, 'already_queued' => 0]);
        $filter = $this->createMock(Filter::class);
        $filter->expects($this->never())->method('getCollection');
        $messages = $this->createMock(SyncRequestMessages::class);
        $messages->expects($this->once())->method('add')->with(['queued' => true, 'items' => 2, 'already_queued' => 0]);

        $controller = new MassSync(
            $this->createContext(
                ['type' => 'Widget', 'action' => 'pull', 'ids' => ['3', '4']],
                $this->createAdminUser('john')
            ),
            $filter,
            $this->createStub(ProcessorFactory::class),
            $publisher,
            $messages,
            $this->createStub(LoggerInterface::class),
            $this->createConfig()
        );
        $controller->execute();

        $this->assertSame([self::REFERER], $this->redirectCalls);
    }

    /**
     * Without posted ids the UI grid selection of the type collection is queued
     *
     * @return void
     */
    public function testGridSelectionIsQueued(): void
    {
        foreach ([true, false] as $isQueued) {
            $case = $isQueued ? 'queued' : 'already queued';
            $result = ['queued' => $isQueued, 'items' => $isQueued ? 2 : 0, 'already_queued' => $isQueued ? 0 : 2];
            $collection = $this->createStub(AbstractCollection::class);
            $processorFactory = $this->createMock(ProcessorFactory::class);
            $processorFactory->expects($this->once())
                ->method('getCollection')
                ->with('Page')
                ->willReturn($collection);
            $selection = $this->createStub(AbstractCollection::class);
            $selection->method('getAllIds')->willReturn(['7', '9']);
            $filter = $this->createMock(Filter::class);
            $filter->expects($this->once())->method('getCollection')->with($collection)->willReturn($selection);

            $publisher = $this->createMock(SyncPublisher::class);
            $publisher->method('isValidRequest')->willReturn(true);
            $publisher->expects($this->once())
                ->method('publish')
                ->with('Page', 'push', [7, 9], 5, 'admin', 'fr_FR')
                ->willReturn($result);
            $messages = $this->createMock(SyncRequestMessages::class);
            $messages->expects($this->once())->method('add')->with($result);

            $controller = new MassSync(
                $this->createContext(['type' => 'Page', 'action' => 'push'], $this->createAdminUser()),
                $filter,
                $processorFactory,
                $publisher,
                $messages,
                $this->createStub(LoggerInterface::class),
                $this->createConfig()
            );
            $controller->execute();

            $this->assertSame([], $this->messages, $case);
            $this->assertSame([self::REFERER], $this->redirectCalls, $case);
        }
    }

    /**
     * An empty selection shows an error and queues nothing
     *
     * @return void
     */
    public function testEmptySelectionQueuesNothing(): void
    {
        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturn(true);
        $publisher->expects($this->never())->method('publish');

        $controller = new MassSync(
            $this->createContext(['type' => 'Block', 'action' => 'pull']),
            $this->createFilter([]),
            $this->createStub(ProcessorFactory::class),
            $publisher,
            $this->createStub(SyncRequestMessages::class),
            $this->createStub(LoggerInterface::class),
            $this->createConfig()
        );
        $controller->execute();

        $this->assertSame([['error', 'An error occurred. Please try again']], $this->messages);
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }

    /**
     * A publish failure is logged and shown as an error
     *
     * @return void
     */
    public function testPublishFailureIsLoggedAndShown(): void
    {
        $publisher = $this->createStub(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturn(true);
        $publisher->method('publish')->willThrowException(new \RuntimeException('Queue down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('critical')
            ->with('Queue down', ['type' => 'Block', 'action' => 'push']);
        $messages = $this->createMock(SyncRequestMessages::class);
        $messages->expects($this->never())->method('add');

        $controller = new MassSync(
            $this->createContext(['type' => 'Block', 'action' => 'push'], $this->createAdminUser()),
            $this->createFilter([5]),
            $this->createStub(ProcessorFactory::class),
            $publisher,
            $messages,
            $logger,
            $this->createConfig()
        );
        $controller->execute();

        $this->assertSame([['error', 'The sync request could not be queued: Queue down']], $this->messages);
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }
}
