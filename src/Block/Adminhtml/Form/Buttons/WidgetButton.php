<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Block\Adminhtml\Form\Buttons;

use Magento\Backend\Block\Widget\Container;
use Magento\Backend\Block\Widget\Context;
use Sutunam\CmsDataSync\Block\Adminhtml\PostActionButtonTrait;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;

class WidgetButton extends Container
{
    use PostActionButtonTrait;

    /**
     * @var ConfigHelper
     */
    protected $configHelper;

    /**
     * @var array
     */
    protected $params;

    /**
     * Constructor
     *
     * @param Context $context
     * @param ConfigHelper $configHelper
     * @param array $params
     * @param array $data
     */
    public function __construct(
        Context $context,
        ConfigHelper $configHelper,
        array $params = [],
        array $data = []
    ) {
        $this->configHelper = $configHelper;
        $this->params = $params;
        parent::__construct($context, $data);
        $buttonData = $this->getButtonData();
        // No empty button when the module is disabled, no button for a new widget instance (nothing to sync yet)
        if ($buttonData && $this->getRequest()->getParam('instance_id')) {
            $this->addButton('sync' . $this->params['action'], $buttonData);
        }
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
            || !$this->_authorization->isAllowed(ConfigHelper::ACL_RESOURCE_SYNC)
        ) {
            return [];
        }

        $label = $this->params['action'] == ApiHelper::REQUEST_SYNC_TYPE_PULL ?
            'Pull from %1' : ($this->params['action'] == ApiHelper::REQUEST_SYNC_TYPE_PUSH ? 'Push to %1' : '');
        return [
            'label' => __($label, $this->configHelper->getSiteName()),
            // No inline handler: the UI button would otherwise go to the admin URL on click
            'on_click' => '',
            'data_attribute' => $this->getSyncItemDataAttribute(
                $this->getActionUrl(),
                (string)$this->params['action'],
                (string)$this->configHelper->getSiteName()
            ),
            'sort_order' => 0,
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
            'cms_data_sync/action/sync',
            [
                "type" => $this->params['type'],
                "action" => $this->params['action'],
                "id" => $this->getRequest()->getParam('instance_id')
            ]
        );
    }
}
