<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Observer\RestartConsumers;

class RestartConsumersTest extends TestCase
{
    /**
     * Create the observer of the config section save
     *
     * @param mixed $changedPaths changed_paths of the event
     * @return Observer
     */
    private function createObserver($changedPaths): Observer
    {
        return new Observer(['event' => new Event(['changed_paths' => $changedPaths])]);
    }

    /**
     * A changed setting restarts the consumers, as an event without changed paths; a save without a change does
     * not
     *
     * @return void
     */
    public function testChangedSettingRestartsConsumers(): void
    {
        $poisonPillPut = $this->createMock(PoisonPillPutInterface::class);
        $poisonPillPut->expects($this->exactly(2))->method('put')->willReturn('version');
        $restart = new RestartConsumers($poisonPillPut, $this->createStub(LoggerInterface::class));

        $restart->execute($this->createObserver(['cms_data_sync/connection/is_overwrite']));
        $restart->execute($this->createObserver(null));
        $restart->execute($this->createObserver([]));
    }

    /**
     * An error is logged with the command to run: the settings are saved anyway
     *
     * @return void
     */
    public function testErrorIsLogged(): void
    {
        $poisonPillPut = $this->createStub(PoisonPillPutInterface::class);
        $poisonPillPut->method('put')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with($this->stringContains('queue:consumers:restart'));

        (new RestartConsumers($poisonPillPut, $logger))
            ->execute($this->createObserver(['cms_data_sync/connection/site_url']));
    }
}
