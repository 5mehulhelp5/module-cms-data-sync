<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Block\Adminhtml\Listing\Buttons;

use Magento\Backend\Block\Widget\Context;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use Sutunam\CmsDataSync\Block\Adminhtml\PostActionButtonTrait;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;

class SyncAllCmsButton implements ButtonProviderInterface
{
    use PostActionButtonTrait;

    /**
     * @var Context
     */
    protected $context;

    /**
     * @var ConfigHelper
     */
    protected $configHelper;

    /**
     * @var array
     */
    protected $data;

    /**
     * Constructor
     *
     * @param Context $context
     * @param ConfigHelper $configHelper
     * @param array $data
     */
    public function __construct(
        Context $context,
        ConfigHelper $configHelper,
        array $data = []
    ) {
        $this->configHelper = $configHelper;
        $this->data = $data;
        $this->context = $context;
    }

    /**
     * Return button attributes array
     *
     * @return array
     */
    public function getButtonData()
    {
        // No button for an admin user who is not allowed to sync: the sync action would refuse it
        if (!$this->configHelper->isEnabled()
            || !$this->context->getAuthorization()->isAllowed(ConfigHelper::ACL_RESOURCE_SYNC)
        ) {
            return [];
        }

        $label = $this->data['action'] == ApiHelper::REQUEST_SYNC_TYPE_PULL ?
            'Pull all from %1' : ($this->data['action'] == ApiHelper::REQUEST_SYNC_TYPE_PUSH ? 'Push all to %1' : '');

        return [
            'label' => __($label, $this->configHelper->getSiteName()),
            'class' => 'primary',
            // No inline handler: the UI button would otherwise go to the admin URL on click
            'on_click' => '',
            'data_attribute' => $this->getPostActionDataAttribute(
                $this->getActionUrl(),
                (string)__('Are you sure you want to sync all?'),
                (string)__('Confirmation')
            ),
        ];
    }

    /**
     * Get action url
     *
     * @return string
     */
    protected function getActionUrl()
    {
        return $this->getUrl(
            'cms_data_sync/action/syncAll',
            [
                'type' => $this->data['type'] ?: '',
                'action' => $this->data['action'] ?: '',
            ]
        );
    }

    /**
     * Generate url by route and parameters
     *
     * @param   string $route
     * @param   array $params
     * @return  string
     */
    public function getUrl($route = '', $params = [])
    {
        return $this->context->getUrlBuilder()->getUrl($route, $params);
    }
}
