<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Plugin\Magento\Backend\Block\Widget\Grid;

use Magento\Backend\Block\Widget\Grid\Massaction as MassactionBlock;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Plugin\Magento\Backend\Block\Widget\Grid\Massaction;

class MassactionTest extends TestCase
{
    /**
     * Create the plugin
     *
     * @param bool $isEnabled
     * @param bool $canSync whether the admin user is allowed to sync
     * @return Massaction
     */
    private function createPlugin(bool $isEnabled, bool $canSync = true): Massaction
    {
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($isEnabled);
        $config->method('getSiteName')->willReturn('Staging');

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static function (string $resource) use ($canSync): bool {
                return $resource === Config::ACL_RESOURCE_SYNC && $canSync;
            }
        );

        return new Massaction($config, $authorization);
    }

    /**
     * The sync mass actions are added with a label naming the remote site when the module is enabled
     *
     * @return void
     */
    public function testSyncItemsAreLabelledWithSiteName(): void
    {
        $cases = [
            'pull array item' => ['sync_pull', ['label' => 'Pull', 'url' => 'pull-url'], 'Pull from Staging'],
            'push array item' => ['sync_push', ['label' => 'Push'], 'Push to Staging'],
            'pull object item' => ['sync_pull', new DataObject(['label' => 'Pull']), 'Pull from Staging'],
        ];

        foreach ($cases as $case => [$itemId, $item, $expectedLabel]) {
            $subject = $this->createStub(MassactionBlock::class);
            $calls = [];
            $proceed = static function ($id, $passedItem) use (&$calls, $subject) {
                $calls[] = [$id, $passedItem];
                return $subject;
            };

            $result = $this->createPlugin(true)->aroundAddItem($subject, $proceed, $itemId, $item);

            $this->assertSame($subject, $result, $case);
            $this->assertCount(1, $calls, $case);
            $this->assertSame($itemId, $calls[0][0], $case);
            $this->assertSame($expectedLabel, (string)$calls[0][1]['label'], $case);
        }
    }

    /**
     * The sync mass actions are not added when the module is disabled
     *
     * @return void
     */
    public function testSyncItemsAreHiddenWhenDisabled(): void
    {
        foreach (['sync_pull', 'sync_push'] as $itemId) {
            $subject = $this->createStub(MassactionBlock::class);
            $proceed = function () {
                $this->fail('The item must not be added');
            };

            $this->assertSame(
                $subject,
                $this->createPlugin(false)->aroundAddItem($subject, $proceed, $itemId, ['label' => 'Sync']),
                $itemId
            );
        }
    }

    /**
     * Other mass actions are added unchanged, whatever the module state
     *
     * @return void
     */
    public function testOtherItemsAreUnchanged(): void
    {
        foreach ([true, false] as $isEnabled) {
            $subject = $this->createStub(MassactionBlock::class);
            $item = ['label' => 'Delete', 'url' => 'delete-url'];
            $calls = [];
            $proceed = static function ($id, $passedItem) use (&$calls) {
                $calls[] = [$id, $passedItem];
                return 'proceeded';
            };

            $result = $this->createPlugin($isEnabled)->aroundAddItem($subject, $proceed, 'delete', $item);

            $this->assertSame('proceeded', $result);
            $this->assertSame([['delete', $item]], $calls);
        }
    }

    /**
     * The sync mass actions are not added for an admin user who is not allowed to sync
     *
     * @return void
     */
    public function testSyncItemsAreHiddenWithoutPermission(): void
    {
        foreach (['sync_pull', 'sync_push'] as $itemId) {
            $subject = $this->createStub(MassactionBlock::class);
            $proceed = function () {
                $this->fail('The item must not be added');
            };

            $this->assertSame(
                $subject,
                $this->createPlugin(true, false)->aroundAddItem($subject, $proceed, $itemId, ['label' => 'Sync']),
                $itemId
            );
        }
    }
}
