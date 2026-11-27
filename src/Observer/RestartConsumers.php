<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;
use Psr\Log\LoggerInterface;

/**
 * Restart the queue consumers when the CMS Data Sync settings are changed
 *
 * The sync consumer is a long-running process that keeps the settings it read when it started (overwrite,
 * skip unchanged, remote URL, credentials...). As "bin/magento queue:consumers:restart", a new poison pill
 * version stops the running consumers after their current message; cron or the process manager starts them
 * again with the new settings.
 */
class RestartConsumers implements ObserverInterface
{
    /**
     * @var PoisonPillPutInterface
     */
    private $poisonPillPut;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param PoisonPillPutInterface $poisonPillPut
     * @param LoggerInterface $logger
     */
    public function __construct(
        PoisonPillPutInterface $poisonPillPut,
        LoggerInterface $logger
    ) {
        $this->poisonPillPut = $poisonPillPut;
        $this->logger = $logger;
    }

    /**
     * Restart the consumers when a setting changed (admin_system_config_changed_section_cms_data_sync)
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $changedPaths = $observer->getEvent()->getData('changed_paths');
        // Saved without a change: the running consumers already have these settings
        if (is_array($changedPaths) && !$changedPaths) {
            return;
        }

        try {
            $this->poisonPillPut->put();
        } catch (\Exception $e) {
            // The settings are saved anyway: they apply once the consumers are restarted
            $this->logger->error(
                'CMS Data Sync: cannot restart the queue consumers after a settings change, run '
                . '"bin/magento queue:consumers:restart": ' . $e->getMessage(),
                ['exception' => get_class($e)]
            );
        }
    }
}
