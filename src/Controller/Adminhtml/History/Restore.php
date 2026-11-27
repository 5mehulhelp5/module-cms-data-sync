<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Controller\Adminhtml\History;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\User;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\History\Restorer;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;
use Sutunam\CmsDataSync\ViewModel\SyncHistory;

/**
 * Restore a CMS page, block or widget instance to a version of its sync history
 */
class Restore extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = SyncHistory::ADMIN_RESOURCE;

    /**
     * @var Restorer
     */
    private $restorer;

    /**
     * @var HistoryResource
     */
    private $historyResource;

    /**
     * @var SyncHistory
     */
    private $syncHistory;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param Context $context
     * @param Restorer $restorer
     * @param HistoryResource $historyResource
     * @param SyncHistory $syncHistory
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        Restorer $restorer,
        HistoryResource $historyResource,
        SyncHistory $syncHistory,
        LoggerInterface $logger
    ) {
        $this->restorer = $restorer;
        $this->historyResource = $historyResource;
        $this->syncHistory = $syncHistory;
        $this->logger = $logger;
        parent::__construct($context);
    }

    /**
     * Restore the version and go back to the edit screen
     *
     * @return Redirect
     */
    public function execute()
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setUrl($this->_redirect->getRefererUrl());

        $historyId = (int)$this->getRequest()->getParam('history_id');
        $entry = $historyId > 0 ? $this->historyResource->getEntry($historyId) : null;
        if ($entry === null) {
            $this->messageManager->addErrorMessage(__('This version of the sync history no longer exists.')->render());
            return $resultRedirect;
        }
        if (!$this->syncHistory->isAllowed((string)$entry[HistoryResource::ENTITY_TYPE])) {
            $this->messageManager->addErrorMessage(__('You are not allowed to restore this version.')->render());
            return $resultRedirect;
        }

        $user = $this->_auth->getUser();
        try {
            $result = $this->restorer->restore($entry, $user instanceof User ? (string)$user->getUserName() : '');
            if (!$result['restored']) {
                $this->messageManager->addNoticeMessage(__('This version is already the current content.')->render());
                return $resultRedirect;
            }
            $this->messageManager->addSuccessMessage(__(
                'The version of %1 "%2" (ID %3) is restored.',
                __($result['entity_type']),
                $result['identifier'],
                $result['entity_id']
            )->render());
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->critical(
                sprintf('Sync history: cannot restore the version ID %d: %s', $historyId, $e->getMessage()),
                ['exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            $this->messageManager->addErrorMessage(__('The version cannot be restored. Please see the log.')->render());
        }

        return $resultRedirect;
    }
}
