<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Ui;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Ui\Component\MassAction;

/**
 * Sync mass actions of the CMS page and block grids
 */
class MassActionTest extends TestCase
{
    private const ACTIONS = [
        ['type' => 'delete', 'label' => 'Delete'],
        ['type' => 'sync_pull', 'label' => 'Pull', 'url' => 'cms_data_sync/page/pull'],
        ['type' => 'sync_push', 'label' => 'Push', 'url' => 'cms_data_sync/page/push'],
    ];

    /**
     * The sync actions are labelled with the remote site name when the sync is enabled
     *
     * @return void
     */
    public function testSyncActionsWhenEnabled(): void
    {
        $actions = $this->prepare(true);

        $this->assertSame(['delete', 'sync_pull', 'sync_push'], array_column($actions, 'type'));
        $this->assertSame('Delete', $actions[0]['label']);
        $this->assertSame('Pull from Staging', (string)$actions[1]['label']);
        $this->assertSame('Push to Staging', (string)$actions[2]['label']);
        $this->assertSame('cms_data_sync/page/pull', $actions[1]['url']);
    }

    /**
     * The sync actions are removed when the sync is disabled, the other actions are kept
     *
     * @return void
     */
    public function testSyncActionsRemovedWhenDisabled(): void
    {
        $this->assertSame([self::ACTIONS[0]], $this->prepare(false));
    }

    /**
     * The sync actions are removed for an admin user who is not allowed to sync, the other actions are kept
     *
     * @return void
     */
    public function testSyncActionsRemovedWithoutPermission(): void
    {
        $this->assertSame([self::ACTIONS[0]], $this->prepare(true, false));
    }

    /**
     * Prepare the mass action component and get its actions
     *
     * @param bool $enabled
     * @param bool $canSync whether the admin user is allowed to sync
     * @return array[]
     */
    private function prepare(bool $enabled, bool $canSync = true): array
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createStub(Processor::class));
        $config = $this->createStub(ConfigHelper::class);
        $config->method('isEnabled')->willReturn($enabled ? '1' : '0');
        $config->method('getSiteName')->willReturn('Staging');

        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->with(ConfigHelper::ACL_RESOURCE_SYNC)->willReturn($canSync);

        $massAction = new MassAction(
            $config,
            $context,
            $authorization,
            [],
            ['config' => ['actions' => self::ACTIONS]]
        );
        $massAction->prepare();

        return $massAction->getConfiguration()['actions'];
    }
}
