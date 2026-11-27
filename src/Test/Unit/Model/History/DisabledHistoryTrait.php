<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\History;

use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * A sync history recorder that keeps no version: the tracked changes run as without history
 */
trait DisabledHistoryTrait
{
    /**
     * Create a recorder of a disabled history (history_limit 0)
     *
     * @return HistoryRecorder
     */
    private function createDisabledHistoryRecorder(): HistoryRecorder
    {
        $configHelper = $this->createStub(ConfigHelper::class);
        $configHelper->method('getHistoryLimit')->willReturn(0);

        return new HistoryRecorder(
            $this->createStub(SnapshotReader::class),
            $this->createStub(HistoryResource::class),
            $configHelper,
            new Json(),
            $this->createStub(LoggerInterface::class)
        );
    }
}
