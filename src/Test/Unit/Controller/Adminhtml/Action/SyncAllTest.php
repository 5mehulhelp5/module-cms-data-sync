<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Controller\Adminhtml\Action;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Controller\Adminhtml\Action\SyncAll;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\Queue\SyncRequestMessages;
use Sutunam\CmsDataSync\Test\Unit\Controller\BackendContextTrait;

class SyncAllTest extends TestCase
{
    use BackendContextTrait;

    private const REFERER = ['url', 'https://admin.test/referer'];

    /**
     * The action changes data, so it accepts POST only: the form key is checked, also when the admin URL secret key
     * is disabled
     *
     * @return void
     */
    public function testAcceptsPostOnly(): void
    {
        $this->assertTrue(is_subclass_of(SyncAll::class, HttpPostActionInterface::class));
        $this->assertFalse(is_subclass_of(SyncAll::class, HttpGetActionInterface::class));
    }

    /**
     * An invalid type/action shows an error and queues nothing
     *
     * @return void
     */
    public function testInvalidRequestQueuesNothing(): void
    {
        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->expects($this->once())->method('isValidRequest')->with('Product', 'pull')->willReturn(false);
        $publisher->expects($this->never())->method('publish');
        $messages = $this->createMock(SyncRequestMessages::class);
        $messages->expects($this->never())->method('add');

        $controller = new SyncAll(
            $this->createContext(['type' => 'Product', 'action' => 'pull'], $this->createAdminUser()),
            $publisher,
            $messages,
            $this->createStub(LoggerInterface::class)
        );
        $controller->execute();

        $this->assertSame([['error', 'Request type/action is invalid']], $this->messages);
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }

    /**
     * A valid request queues all the items of the type, and reports "queued" or "already queued"
     *
     * @return void
     */
    public function testValidRequestQueuesAllItems(): void
    {
        foreach ([true, false] as $isQueued) {
            $case = $isQueued ? 'queued' : 'already queued';
            $result = ['queued' => $isQueued, 'items' => 0, 'already_queued' => 0];
            $publisher = $this->createMock(SyncPublisher::class);
            $publisher->method('isValidRequest')->willReturn(true);
            $publisher->expects($this->once())
                ->method('publish')
                ->with('Widget', 'push', null, 5, 'john', 'fr_FR')
                ->willReturn($result);
            $messages = $this->createMock(SyncRequestMessages::class);
            $messages->expects($this->once())->method('add')->with($result);

            $controller = new SyncAll(
                $this->createContext(['type' => 'Widget', 'action' => 'push'], $this->createAdminUser('john')),
                $publisher,
                $messages,
                $this->createStub(LoggerInterface::class)
            );
            $controller->execute();

            $this->assertSame([], $this->messages, $case);
            $this->assertSame([self::REFERER], $this->redirectCalls, $case);
        }
    }

    /**
     * Without an admin user the request is queued with an empty user and locale
     *
     * @return void
     */
    public function testRequestWithoutAdminUser(): void
    {
        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturn(true);
        $publisher->expects($this->once())->method('publish')->with('Block', 'pull', null, 0, '', '')
            ->willReturn(['queued' => true, 'items' => 0, 'already_queued' => 0]);

        $controller = new SyncAll(
            $this->createContext(['type' => 'Block', 'action' => 'pull']),
            $publisher,
            $this->createStub(SyncRequestMessages::class),
            $this->createStub(LoggerInterface::class)
        );
        $controller->execute();

        $this->assertSame([self::REFERER], $this->redirectCalls);
    }

    /**
     * A request that cannot be queued shows the reason given by the publisher
     *
     * @return void
     */
    public function testLocalizedPublishFailureShowsItsMessage(): void
    {
        $publisher = $this->createStub(SyncPublisher::class);
        $publisher->method('isValidRequest')->willReturn(true);
        $publisher->method('publish')->willThrowException(
            new LocalizedException(__('The sync request could not be queued: %1', 'no bulk'))
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $logger->expects($this->never())->method('critical');

        $controller = new SyncAll(
            $this->createContext(['type' => 'Page', 'action' => 'push'], $this->createAdminUser()),
            $publisher,
            $this->createStub(SyncRequestMessages::class),
            $logger
        );
        $controller->execute();

        $this->assertSame([['error', 'The sync request could not be queued: no bulk']], $this->messages);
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
            ->with('Queue down', ['type' => 'Page', 'action' => 'pull']);
        $messages = $this->createMock(SyncRequestMessages::class);
        $messages->expects($this->never())->method('add');

        $controller = new SyncAll(
            $this->createContext(['type' => 'Page', 'action' => 'pull'], $this->createAdminUser()),
            $publisher,
            $messages,
            $logger
        );
        $controller->execute();

        $this->assertSame([['error', 'The sync request could not be queued: Queue down']], $this->messages);
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }
}
