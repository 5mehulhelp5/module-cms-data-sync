<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Ui\Component;

use Magento\Framework\AuthorizationInterface;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;

class MassAction extends \Magento\Ui\Component\MassAction
{
    /**
     * @var ConfigHelper
     */
    protected $configHelper;

    /**
     * @var AuthorizationInterface
     */
    private $authorization;

    /**
     * Constructor
     *
     * @param ConfigHelper $configHelper
     * @param ContextInterface $context
     * @param AuthorizationInterface $authorization
     * @param array $components
     * @param array $data
     */
    public function __construct(
        ConfigHelper $configHelper,
        ContextInterface $context,
        AuthorizationInterface $authorization,
        array $components = [],
        array $data = []
    ) {
        $this->configHelper = $configHelper;
        $this->authorization = $authorization;
        parent::__construct($context, $components, $data);
    }

    /**
     * Prepare massaction sync
     *
     * @return void
     */
    public function prepare()
    {
        parent::prepare();
        $config = $this->getConfiguration();
        $syncAction = ['sync_pull', 'sync_push'];
        $allowedActions = [];
        // No sync action for an admin user who is not allowed to sync: the sync action would refuse it
        $canSync = $this->configHelper->isEnabled()
            && $this->authorization->isAllowed(ConfigHelper::ACL_RESOURCE_SYNC);
        foreach ($config['actions'] as $action) {
            if (in_array($action['type'], $syncAction) && !$canSync) {
                continue;
            }

            if ($action['type'] == 'sync_pull') {
                $action['label'] = __('Pull from %1', $this->configHelper->getSiteName());
            }

            if ($action['type'] == 'sync_push') {
                $action['label'] = __('Push to %1', $this->configHelper->getSiteName());
            }

            $allowedActions[] = $action;
        }
        $config['actions'] = $allowedActions;
        $this->setData('config', (array)$config);
    }
}
