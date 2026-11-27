<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Controller\Adminhtml\Action;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\User\Model\User;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\Queue\SyncConsumer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

class Sync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Sutunam_CmsDataSync::cms_data_sync';

    /**
     * Seconds the button waits for a queued sync of the same CMS type
     */
    private const LOCK_WAIT = 5;

    /**
     * @var ProcessorFactory
     */
    protected $processorFactory;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var ItemSyncer
     */
    private $itemSyncer;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * Constructor
     *
     * @param Action\Context $context
     * @param ProcessorFactory $processorFactory
     * @param SyncResultLogger $resultLogger
     * @param ItemSyncer $itemSyncer
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        Action\Context $context,
        ProcessorFactory $processorFactory,
        SyncResultLogger $resultLogger,
        ItemSyncer $itemSyncer,
        LockManagerInterface $lockManager
    ) {
        $this->processorFactory = $processorFactory;
        $this->resultLogger = $resultLogger;
        $this->itemSyncer = $itemSyncer;
        $this->lockManager = $lockManager;
        parent::__construct($context);
    }

    /**
     * Pull or push one CMS item immediately
     *
     * It takes the lock of its CMS type, as the queue consumer: a queued sync of the same type could look up the
     * same remote item at the same time, and both would create it on the remote host.
     *
     * @return Redirect|ResultInterface|(Redirect&ResultInterface)
     */
    public function execute()
    {
        $type = (string)$this->getRequest()->getParam('type');
        $action = (string)$this->getRequest()->getParam('action');
        $id = (string)$this->getRequest()->getParam('id');
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setUrl($this->_redirect->getRefererUrl());

        if (!$id
            || !$this->processorFactory->hasProcessor($type)
            || !in_array($action, [ApiHelper::REQUEST_SYNC_TYPE_PULL, ApiHelper::REQUEST_SYNC_TYPE_PUSH], true)
        ) {
            $this->messageManager->addErrorMessage(__("An error occurred. Please try again"));
            return $resultRedirect;
        }

        $user = $this->_auth->getUser();
        $this->resultLogger->setRequestedBy($user instanceof User ? (string)$user->getUserName() : '');
        $lockName = SyncConsumer::TYPE_LOCK_PREFIX . strtolower($type);
        if (!$this->lockManager->lock($lockName, self::LOCK_WAIT)) {
            $this->messageManager->addErrorMessage(
                __('Another sync of the same CMS type is running. Please retry when it is done.')
            );
            return $resultRedirect;
        }
        try {
            $result = $this->itemSyncer->sync($this->processorFactory->create($type, []), $type, $action, $id);
        } finally {
            $this->lockManager->unlock($lockName);
        }

        if (!empty($result['success']) && !empty($result['success_message'])) {
            $this->messageManager->addSuccessMessage((string)$result['success_message']);
        }
        if (!empty($result['error_message'])) {
            $this->messageManager->addErrorMessage((string)$result['error_message']);
        }
        if (!empty($result['notice_message'])) {
            $this->messageManager->addNoticeMessage((string)$result['notice_message']);
        }

        return $resultRedirect;
    }
}
