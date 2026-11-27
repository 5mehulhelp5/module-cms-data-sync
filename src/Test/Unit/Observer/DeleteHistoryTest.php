<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Observer;

use Magento\Cms\Model\Block;
use Magento\Cms\Model\Page;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Widget\Model\Widget\Instance;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;
use Sutunam\CmsDataSync\Observer\DeleteHistory;

class DeleteHistoryTest extends TestCase
{
    /**
     * The versions of a deleted page, block or widget instance are deleted; other objects are ignored
     *
     * @return void
     */
    public function testDeletesVersionsOfDeletedItem(): void
    {
        $resource = $this->createStub(HistoryResource::class);
        $deleted = [];
        $resource->method('deleteEntries')->willReturnCallback(function (string $type, int $id) use (&$deleted) {
            $deleted[] = $type . '/' . $id;
            return 1;
        });
        $observer = new DeleteHistory($resource, $this->createStub(LoggerInterface::class));

        foreach ([Block::class, Page::class, Instance::class] as $class) {
            $item = $this->createStub($class);
            $item->method('getId')->willReturn(3);
            $observer->execute(new Observer(['event' => new Event(['data_object' => $item])]));
        }
        $observer->execute(new Observer(['event' => new Event(['data_object' => new DataObject(['id' => 3])])]));

        $this->assertSame(['Block/3', 'Page/3', 'Widget/3'], $deleted);
    }

    /**
     * An error is logged and never thrown: the item is deleted anyway
     *
     * @return void
     */
    public function testErrorIsLogged(): void
    {
        $resource = $this->createStub(HistoryResource::class);
        $resource->method('deleteEntries')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $block = $this->createStub(Block::class);
        $block->method('getId')->willReturn(3);

        $observer = new Observer(['event' => new Event(['data_object' => $block])]);
        (new DeleteHistory($resource, $logger))->execute($observer);
    }
}
