<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Controller\Adminhtml\Action;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface as HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;
use Magento\User\Model\User;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ProcessorFactory;
use Sutunam\CmsDataSync\Model\Queue\SyncPublisher;
use Sutunam\CmsDataSync\Model\Queue\SyncRequestMessages;

class MassSync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Sutunam_CmsDataSync::cms_data_sync';

    /**
     * @var Filter
     */
    protected $filter;

    /**
     * @var ProcessorFactory
     */
    protected $processorFactory;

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
     * @var ConfigHelper
     */
    private $configHelper;

    /**
     * Constructor
     *
     * @param Action\Context $context
     * @param Filter $filter
     * @param ProcessorFactory $processorFactory
     * @param SyncPublisher $syncPublisher
     * @param SyncRequestMessages $requestMessages
     * @param LoggerInterface $logger
     * @param ConfigHelper $configHelper
     */
    public function __construct(
        Action\Context $context,
        Filter $filter,
        ProcessorFactory $processorFactory,
        SyncPublisher $syncPublisher,
        SyncRequestMessages $requestMessages,
        LoggerInterface $logger,
        ConfigHelper $configHelper
    ) {
        $this->filter = $filter;
        $this->processorFactory = $processorFactory;
        $this->syncPublisher = $syncPublisher;
        $this->requestMessages = $requestMessages;
        $this->logger = $logger;
        $this->configHelper = $configHelper;
        parent::__construct($context);
    }

    /**
     * Queue the pull/push of the selected items
     *
     * @return Redirect|ResultInterface|(Redirect&ResultInterface)
     * @throws LocalizedException
     */
    public function execute()
    {
        $type = (string)$this->getRequest()->getParam('type');
        $action = (string)$this->getRequest()->getParam('action');
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setUrl($this->_redirect->getRefererUrl());

        if (!$this->syncPublisher->isValidRequest($type, $action)) {
            $this->messageManager->addErrorMessage(__("An error occurred. Please try again"));
            return $resultRedirect;
        }

        // The selected items exist on my host: without overwrite, every one of them would be skipped
        if ($action === ApiHelper::REQUEST_SYNC_TYPE_PULL && !$this->configHelper->isOverwrite()) {
            $this->messageManager->addNoticeMessage(
                __('Nothing to pull: "Overwrite Existing Data" is disabled, so the selected items are not changed.')
            );
            return $resultRedirect;
        }

        $ids = $this->getRequest()->getParam('ids');
        if (!$ids) {
            $ids = $this->filter->getCollection($this->processorFactory->getCollection($type))->getAllIds();
        }
        if (!$ids) {
            $this->messageManager->addErrorMessage(__("An error occurred. Please try again"));
            return $resultRedirect;
        }

        try {
            $user = $this->_auth->getUser();
            $result = $this->syncPublisher->publish(
                $type,
                $action,
                array_map('intval', (array)$ids),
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
