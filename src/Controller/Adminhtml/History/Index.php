<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Controller\Adminhtml\History;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Result\Layout;
use Sutunam\CmsDataSync\ViewModel\SyncHistory;

/**
 * Version list of a CMS item, loaded by the sync history modal of its edit screen when it opens
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = SyncHistory::ADMIN_RESOURCE;

    /**
     * Layout handle and block of the version list
     */
    private const LAYOUT_HANDLE = 'cms_data_sync_history_index';
    private const LIST_BLOCK = 'cms_data_sync.history.list';

    /**
     * @var SyncHistory
     */
    private $syncHistory;

    /**
     * Constructor
     *
     * @param Context $context
     * @param SyncHistory $syncHistory
     */
    public function __construct(
        Context $context,
        SyncHistory $syncHistory
    ) {
        $this->syncHistory = $syncHistory;
        parent::__construct($context);
    }

    /**
     * Render the version list (HTML) of the CMS item given by type and id
     *
     * @return Layout|Raw
     */
    public function execute()
    {
        $type = (string)$this->getRequest()->getParam('type');
        $id = (int)$this->getRequest()->getParam('id');
        if ($id <= 0) {
            return $this->createErrorResult(400, (string)__('The CMS item of the sync history is not valid.'));
        }
        if (!$this->syncHistory->isAllowed($type)) {
            return $this->createErrorResult(
                403,
                (string)__('You are not allowed to view the sync history of this item.')
            );
        }

        /** @var Layout $resultLayout */
        $resultLayout = $this->resultFactory->create(ResultFactory::TYPE_LAYOUT);
        $resultLayout->addHandle(self::LAYOUT_HANDLE);
        $list = $resultLayout->getLayout()->getBlock(self::LIST_BLOCK);
        if ($list instanceof AbstractBlock) {
            $list->setData('entity_type', $type);
            $list->setData('entity_id', $id);
        }

        return $resultLayout;
    }

    /**
     * Plain text error response
     *
     * @param int $httpCode
     * @param string $message
     * @return Raw
     */
    private function createErrorResult(int $httpCode, string $message): Raw
    {
        /** @var Raw $resultRaw */
        $resultRaw = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $resultRaw->setHttpResponseCode($httpCode);

        return $resultRaw->setContents($message);
    }
}
