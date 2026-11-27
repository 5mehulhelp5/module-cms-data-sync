<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Controller\Adminhtml\Action;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\User\Model\User;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Controller\Adminhtml\Action\Sync;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Sutunam\CmsDataSync\Test\Unit\Controller\BackendContextTrait;

class SyncTest extends TestCase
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
        $this->assertTrue(is_subclass_of(Sync::class, HttpPostActionInterface::class));
        $this->assertFalse(is_subclass_of(Sync::class, HttpGetActionInterface::class));
    }

    /**
     * Create the controller
     *
     * @param array<string, mixed> $params
     * @param ProcessorFactory $processorFactory
     * @param SyncResultLogger $resultLogger
     * @param ItemSyncer $itemSyncer
     * @param User|null $user
     * @param LockManagerInterface|null $lockManager a lock manager that gives every lock when null
     * @return Sync
     */
    private function createController(
        array $params,
        ProcessorFactory $processorFactory,
        SyncResultLogger $resultLogger,
        ItemSyncer $itemSyncer,
        ?User $user = null,
        ?LockManagerInterface $lockManager = null
    ): Sync {
        if ($lockManager === null) {
            $lockManager = $this->createStub(LockManagerInterface::class);
            $lockManager->method('lock')->willReturn(true);
        }

        return new Sync(
            $this->createContext($params, $user),
            $processorFactory,
            $resultLogger,
            $itemSyncer,
            $lockManager
        );
    }

    /**
     * Create a processor factory knowing the Block and Page types
     *
     * @param ProcessorInterface|null $processor processor returned by create()
     * @return ProcessorFactory
     */
    private function createProcessorFactory(?ProcessorInterface $processor = null): ProcessorFactory
    {
        $factory = $this->createStub(ProcessorFactory::class);
        $factory->method('hasProcessor')->willReturnCallback(
            static function (string $type): bool {
                return in_array($type, ['Block', 'Page'], true);
            }
        );
        $factory->method('create')->willReturn($processor ?? $this->createStub(ProcessorInterface::class));

        return $factory;
    }

    /**
     * An invalid request shows an error, redirects back and syncs nothing
     *
     * @return void
     */
    public function testInvalidRequestRedirectsWithError(): void
    {
        $cases = [
            'missing id' => ['type' => 'Block', 'action' => 'pull'],
            'empty id' => ['type' => 'Block', 'action' => 'pull', 'id' => ''],
            'unknown type' => ['type' => 'Product', 'action' => 'pull', 'id' => '5'],
            'missing type' => ['action' => 'push', 'id' => '5'],
            'unknown action' => ['type' => 'Block', 'action' => 'delete', 'id' => '5'],
            'missing action' => ['type' => 'Page', 'id' => '5'],
        ];

        foreach ($cases as $case => $params) {
            $itemSyncer = $this->createMock(ItemSyncer::class);
            $itemSyncer->expects($this->never())->method('sync');
            $resultLogger = $this->createMock(SyncResultLogger::class);
            $resultLogger->expects($this->never())->method('setRequestedBy');

            $controller = $this->createController($params, $this->createProcessorFactory(), $resultLogger, $itemSyncer);
            $controller->execute();

            $this->assertSame([['error', 'An error occurred. Please try again']], $this->messages, $case);
            $this->assertSame([self::REFERER], $this->redirectCalls, $case);
        }
    }

    /**
     * A valid request syncs the item with the processor of the type and shows the result messages
     *
     * @return void
     */
    public function testValidRequestSyncsItemAndShowsMessages(): void
    {
        $processor = $this->createStub(ProcessorInterface::class);
        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('hasProcessor')->with('Block')->willReturn(true);
        $processorFactory->expects($this->once())->method('create')->with('Block', [])->willReturn($processor);

        $resultLogger = $this->createMock(SyncResultLogger::class);
        $resultLogger->expects($this->once())->method('setRequestedBy')->with('john');

        $itemSyncer = $this->createMock(ItemSyncer::class);
        $itemSyncer->expects($this->once())
            ->method('sync')
            ->with($processor, 'Block', 'push', '12')
            ->willReturn([
                'success' => true,
                'success_message' => 'Pushed',
                'error_message' => 'Some store failed',
                'notice_message' => 'Media skipped',
            ]);

        $controller = $this->createController(
            ['type' => 'Block', 'action' => 'push', 'id' => '12'],
            $processorFactory,
            $resultLogger,
            $itemSyncer,
            $this->createAdminUser('john')
        );
        $controller->execute();

        $this->assertSame(
            [['success', 'Pushed'], ['error', 'Some store failed'], ['notice', 'Media skipped']],
            $this->messages
        );
        $this->assertSame([self::REFERER], $this->redirectCalls);
        $this->assertSame(['redirect'], $this->resultTypes);
    }

    /**
     * The success message is only shown for a successful sync, and empty messages are not shown
     *
     * @return void
     */
    public function testMessagesFollowSyncResult(): void
    {
        $cases = [
            'failed sync' => [
                ['success' => false, 'success_message' => 'Pulled', 'error_message' => 'Not found'],
                [['error', 'Not found']],
            ],
            'success without message' => [['success' => true, 'success_message' => ''], []],
            'skipped item' => [
                ['success' => true, 'notice_message' => 'Overwrite disabled'],
                [['notice', 'Overwrite disabled']],
            ],
            'empty result' => [[], []],
        ];

        foreach ($cases as $case => [$result, $expectedMessages]) {
            $itemSyncer = $this->createStub(ItemSyncer::class);
            $itemSyncer->method('sync')->willReturn($result);

            $controller = $this->createController(
                ['type' => 'Page', 'action' => 'pull', 'id' => '3'],
                $this->createProcessorFactory(),
                $this->createStub(SyncResultLogger::class),
                $itemSyncer,
                $this->createAdminUser()
            );
            $controller->execute();

            $this->assertSame($expectedMessages, $this->messages, $case);
        }
    }

    /**
     * Without a logged-in admin user the sync is recorded as requested by nobody
     *
     * @return void
     */
    public function testRequestedByIsEmptyWithoutAdminUser(): void
    {
        $resultLogger = $this->createMock(SyncResultLogger::class);
        $resultLogger->expects($this->once())->method('setRequestedBy')->with('');
        $itemSyncer = $this->createStub(ItemSyncer::class);
        $itemSyncer->method('sync')->willReturn(['success' => true]);

        $controller = $this->createController(
            ['type' => 'Block', 'action' => 'pull', 'id' => '1'],
            $this->createProcessorFactory(),
            $resultLogger,
            $itemSyncer
        );
        $controller->execute();

        $this->assertSame([], $this->messages);
    }

    /**
     * The sync runs inside the lock of its CMS type, released after the sync
     *
     * @return void
     */
    public function testSyncTakesAndReleasesTheTypeLock(): void
    {
        $calls = [];
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects($this->once())->method('lock')->with('sutunam_cms_data_sync_block', 5)
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'lock';
                return true;
            });
        $lockManager->expects($this->once())->method('unlock')->with('sutunam_cms_data_sync_block')
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'unlock';
                return true;
            });
        $itemSyncer = $this->createStub(ItemSyncer::class);
        $itemSyncer->method('sync')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'sync';
            return ['success' => true];
        });

        $this->createController(
            ['type' => 'Block', 'action' => 'push', 'id' => '12'],
            $this->createProcessorFactory(),
            $this->createStub(SyncResultLogger::class),
            $itemSyncer,
            $this->createAdminUser(),
            $lockManager
        )->execute();

        $this->assertSame(['lock', 'sync', 'unlock'], $calls);
    }

    /**
     * While another sync of the same CMS type runs, nothing is synced and an error is shown
     *
     * @return void
     */
    public function testBusyTypeLockSyncsNothing(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $lockManager->expects($this->never())->method('unlock');
        $itemSyncer = $this->createMock(ItemSyncer::class);
        $itemSyncer->expects($this->never())->method('sync');

        $this->createController(
            ['type' => 'Page', 'action' => 'pull', 'id' => '3'],
            $this->createProcessorFactory(),
            $this->createStub(SyncResultLogger::class),
            $itemSyncer,
            $this->createAdminUser(),
            $lockManager
        )->execute();

        $this->assertSame(
            [['error', 'Another sync of the same CMS type is running. Please retry when it is done.']],
            $this->messages
        );
        $this->assertSame([self::REFERER], $this->redirectCalls);
    }
}
