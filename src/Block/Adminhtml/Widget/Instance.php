<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Block\Adminhtml\Widget;

use Magento\Backend\Block\Widget\Context;
use Sutunam\CmsDataSync\Block\Adminhtml\PostActionButtonTrait;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;

class Instance extends \Magento\Widget\Block\Adminhtml\Widget\Instance
{
    use PostActionButtonTrait;

    /**
     * @var ConfigHelper
     */
    protected $configHelper;

    /**
     * Constructor
     *
     * @param ConfigHelper $configHelper
     * @param Context $context
     */
    public function __construct(
        ConfigHelper $configHelper,
        Context $context
    ) {
        $this->configHelper = $configHelper;
        parent::__construct($context);
    }

    /**
     * Block constructor
     *
     * @return void
     */
    protected function _construct()
    {
        parent::_construct();
        // No button for an admin user who is not allowed to sync: the sync action would refuse it
        if ($this->configHelper->isEnabled()
            && $this->_authorization->isAllowed(ConfigHelper::ACL_RESOURCE_SYNC)
        ) {
            $this->buttonList->add('push_all', [
                'label' => __('Push all to %1', $this->configHelper->getSiteName()),
                'class' => 'primary',
                // No inline handler: the UI button would otherwise go to the admin URL on click
                'on_click' => '',
                'data_attribute' => $this->getPostActionDataAttribute(
                    $this->getActionUrl(ApiHelper::REQUEST_SYNC_TYPE_PUSH),
                    (string)__('Are you sure you want to sync all?'),
                    (string)__('Confirmation')
                ),
            ]);
            $this->buttonList->add('pull_all', [
                'label' => __('Pull all from %1', $this->configHelper->getSiteName()),
                'class' => 'primary',
                // No inline handler: the UI button would otherwise go to the admin URL on click
                'on_click' => '',
                'data_attribute' => $this->getPostActionDataAttribute(
                    $this->getActionUrl(ApiHelper::REQUEST_SYNC_TYPE_PULL),
                    (string)__('Are you sure you want to sync all?'),
                    (string)__('Confirmation')
                ),
            ]);
        }
    }

    /**
     * Get action url
     *
     * @param string $action
     * @return string
     */
    protected function getActionUrl($action)
    {
        return $this->getUrl(
            'cms_data_sync/action/syncAll',
            [
                'type' => ApiHelper::CMS_TYPE_WIDGET,
                'action' => $action
            ]
        );
    }
}
