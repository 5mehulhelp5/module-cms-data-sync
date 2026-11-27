<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Block\Adminhtml\Form\Buttons;

use Magento\Backend\Block\Widget\Container;
use Magento\Backend\Block\Widget\Context;
use Magento\Framework\Exception\LocalizedException;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\ViewModel\SyncHistory;

/**
 * "Sync History" button of the widget instance form: opens the modal of the sync history versions
 */
class WidgetHistoryButton extends Container
{
    public const ID_PARAM = 'instance_id';

    /**
     * @var SyncHistory
     */
    private $syncHistory;

    /**
     * Constructor
     *
     * @param Context $context
     * @param SyncHistory $syncHistory
     * @param array $data
     */
    public function __construct(
        Context $context,
        SyncHistory $syncHistory,
        array $data = []
    ) {
        $this->syncHistory = $syncHistory;
        parent::__construct($context, $data);
    }

    /**
     * Add the button when the widget instance has a version that the admin user can restore
     *
     * @return $this
     * @throws LocalizedException
     */
    protected function _prepareLayout()
    {
        if ($this->syncHistory->isAvailable(ApiHelper::CMS_TYPE_WIDGET, self::ID_PARAM)) {
            $this->addButton(
                'sync_history',
                $this->syncHistory->getButtonData(
                    $this->syncHistory->getCount(ApiHelper::CMS_TYPE_WIDGET, self::ID_PARAM)
                )
            );
        }

        return parent::_prepareLayout();
    }
}
