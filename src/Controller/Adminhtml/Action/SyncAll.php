<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Controller\Adminhtml\Action;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\User;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\Queue\SyncRequestMessages;

class SyncAll extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Sutunam_CmsDataSync::cms_data_sync';

    /**
     * @var SyncPublisher
     */
    private $syncPublisher;

    /**
     * @var SyncRequestMessages
     */
    private $requestMessages;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param Action\Context $context
     * @param SyncPublisher $syncPublisher
     * @param SyncRequestMessages $requestMessages
     * @param LoggerInterface $logger
     */
    public function __construct(
        Action\Context $context,
        SyncPublisher $syncPublisher,
        SyncRequestMessages $requestMessages,
        LoggerInterface $logger
    ) {
        $this->syncPublisher = $syncPublisher;
        $this->requestMessages = $requestMessages;
        $this->logger = $logger;
        parent::__construct($context);
    }

    /**
     * Queue the pull/push of all items of a CMS type
     *
     * @return ResponseInterface|Redirect|(Redirect&ResultInterface)|ResultInterface
     */
    public function execute()
    {
        $type = (string)$this->getRequest()->getParam('type');
        $action = (string)$this->getRequest()->getParam('action');
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setUrl($this->_redirect->getRefererUrl());

        if (!$this->syncPublisher->isValidRequest($type, $action)) {
            $this->messageManager->addErrorMessage(__('Request type/action is invalid'));
            return $resultRedirect;
        }

        try {
            $user = $this->_auth->getUser();
            $result = $this->syncPublisher->publish(
                $type,
                $action,
                null,
                $user instanceof User ? (int)$user->getId() : 0,
                $user instanceof User ? (string)$user->getUserName() : '',
                $user instanceof User ? (string)$user->getInterfaceLocale() : ''
            );
            $this->requestMessages->add($result);
        } catch (LocalizedException $e) {
            $this->logger->error($e->getMessage(), ['type' => $type, 'action' => $action]);
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage(), ['type' => $type, 'action' => $action]);
            $this->messageManager->addErrorMessage(__('The sync request could not be queued: %1', $e->getMessage()));
        }

        return $resultRedirect;
    }
}
