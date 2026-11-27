<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Observer;

use Magento\Cms\Model\Block;
use Magento\Cms\Model\Page;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Widget\Model\Widget\Instance as WidgetInstance;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * Delete the sync history of a deleted CMS page, block or widget instance
 *
 * Its versions cannot be restored any more, and its ID could be given to another item.
 */
class DeleteHistory implements ObserverInterface
{
    /**
     * @var HistoryResource
     */
    private $historyResource;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param HistoryResource $historyResource
     * @param LoggerInterface $logger
     */
    public function __construct(
        HistoryResource $historyResource,
        LoggerInterface $logger
    ) {
        $this->historyResource = $historyResource;
        $this->logger = $logger;
    }

    /**
     * Delete the versions of the deleted item (cms_block/cms_page/widget_widget_instance_delete_after)
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $item = $observer->getEvent()->getData('data_object');
        $type = match (true) {
            $item instanceof Block => ApiHelper::CMS_TYPE_BLOCK,
            $item instanceof Page => ApiHelper::CMS_TYPE_PAGE,
            $item instanceof WidgetInstance => ApiHelper::CMS_TYPE_WIDGET,
            default => null,
        };
        $id = $type !== null ? (int)$item->getId() : 0;
        if ($id <= 0) {
            return;
        }

        try {
            $this->historyResource->deleteEntries($type, $id);
        } catch (\Exception $e) {
            // The item is deleted anyway: its versions stay, they are no longer shown
            $this->logger->error(
                sprintf('Sync history: cannot delete the versions of %s ID %d: %s', $type, $id, $e->getMessage()),
                ['exception' => get_class($e)]
            );
        }
    }
}
