<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Controller\Adminhtml\History;

use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Controller\Adminhtml\History\Index;
use Sutunam\CmsDataSync\Test\Unit\Controller\BackendContextTrait;
use Sutunam\CmsDataSync\ViewModel\SyncHistory;

class IndexTest extends TestCase
{
    use BackendContextTrait;

    /**
     * An invalid item ID answers 400 with its own message, without checking the permission
     *
     * @return void
     */
    public function testInvalidIdIsRefused(): void
    {
        $syncHistory = $this->createMock(SyncHistory::class);
        $syncHistory->expects($this->never())->method('isAllowed');
        $raw = $this->createMock(Raw::class);
        $raw->expects($this->once())->method('setHttpResponseCode')->with(400)->willReturnSelf();
        $raw->expects($this->once())->method('setContents')
            ->with('The CMS item of the sync history is not valid.')->willReturnSelf();

        $result = (new Index($this->createContext(['type' => 'Block', 'id' => '0'], null, $raw), $syncHistory))
            ->execute();

        $this->assertSame($raw, $result);
        $this->assertSame([ResultFactory::TYPE_RAW], $this->resultTypes);
    }

    /**
     * An admin user who may not see the history of the item gets 403 with a message about the list, not a restore
     *
     * @return void
     */
    public function testNotAllowedListIsRefused(): void
    {
        $syncHistory = $this->createMock(SyncHistory::class);
        $syncHistory->expects($this->once())->method('isAllowed')->with('Page')->willReturn(false);
        $raw = $this->createMock(Raw::class);
        $raw->expects($this->once())->method('setHttpResponseCode')->with(403)->willReturnSelf();
        $raw->expects($this->once())->method('setContents')
            ->with('You are not allowed to view the sync history of this item.')->willReturnSelf();

        $result = (new Index($this->createContext(['type' => 'Page', 'id' => '7'], null, $raw), $syncHistory))
            ->execute();

        $this->assertSame($raw, $result);
    }
}
