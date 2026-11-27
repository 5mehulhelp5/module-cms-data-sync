<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Block\Adminhtml\Form\Buttons;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use Sutunam\CmsDataSync\ViewModel\SyncHistory;

/**
 * "Sync History" button of the CMS page and block forms: opens the modal of the sync history versions
 */
class HistoryButton implements ButtonProviderInterface
{
    /**
     * @var SyncHistory
     */
    private $syncHistory;

    /**
     * @var string
     */
    private $type;

    /**
     * @var string
     */
    private $idParam;

    /**
     * Constructor
     *
     * @param SyncHistory $syncHistory
     * @param string $type CMS type: Block or Page
     * @param string $idParam Request parameter of the item ID
     */
    public function __construct(
        SyncHistory $syncHistory,
        string $type = '',
        string $idParam = ''
    ) {
        $this->syncHistory = $syncHistory;
        $this->type = $type;
        $this->idParam = $idParam;
    }

    /**
     * Get the button data, empty when the item has no version or the admin user cannot restore it
     *
     * @return array<string, mixed>
     */
    public function getButtonData()
    {
        if (!$this->syncHistory->isAvailable($this->type, $this->idParam)) {
            return [];
        }

        return $this->syncHistory->getButtonData($this->syncHistory->getCount($this->type, $this->idParam));
    }
}
