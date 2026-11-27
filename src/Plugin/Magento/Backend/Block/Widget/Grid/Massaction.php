<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Plugin\Magento\Backend\Block\Widget\Grid;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Sutunam\CmsDataSync\Helper\Config;

class Massaction
{
    /**
     * @var Config
     */
    protected $configHelper;

    /**
     * @var AuthorizationInterface
     */
    private $authorization;

    /**
     * Constructor
     *
     * @param Config $configHelper
     * @param AuthorizationInterface $authorization
     */
    public function __construct(Config $configHelper, AuthorizationInterface $authorization)
    {
        $this->configHelper = $configHelper;
        $this->authorization = $authorization;
    }

    /**
     * Around Add item to massaction
     *
     * @param \Magento\Backend\Block\Widget\Grid\Massaction $subject
     * @param \Closure $proceed
     * @param string $itemId
     * @param array|DataObject $item
     * @return \Magento\Backend\Block\Widget\Grid\Massaction|mixed
     */
    public function aroundAddItem(
        \Magento\Backend\Block\Widget\Grid\Massaction $subject,
        \Closure $proceed,
        $itemId,
        $item
    ) {
        $syncAction = ['sync_pull', 'sync_push'];

        if ($itemId == 'sync_pull') {
            $item['label'] = __('Pull from %1', $this->configHelper->getSiteName());
        }

        if ($itemId == 'sync_push') {
            $item['label'] = __('Push to %1', $this->configHelper->getSiteName());
        }

        // No sync action when the module is disabled or for an admin user who is not allowed to sync
        if (in_array($itemId, $syncAction)
            && (!$this->configHelper->isEnabled()
                || !$this->authorization->isAllowed(Config::ACL_RESOURCE_SYNC))
        ) {
            return $subject;
        }

        return $proceed($itemId, $item);
    }
}
